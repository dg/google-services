<?php declare(strict_types=1);

namespace DG\Google\Gmail;

use DG\Google\AuthException;
use Google\Service\{Exception as GoogleException, Gmail};
use GuzzleHttp\Exception\GuzzleException;
use Nette\Mail\{HtmlComposer, Message as MailMessage};
use Nette\Utils\{FileSystem, Strings};
use function count, in_array, is_string, sprintf, strlen;
use const ENT_HTML5, ENT_QUOTES;


class Manager
{
	/** Gmail caps the total *encoded* RFC 2822 message at 25 MB. base64 expands by ~33 %, so cap raw input at 18 MB. */
	private const MaxAttachmentBytes = 18 * 1024 * 1024;
	private const BatchSize = 10;

	/** Seconds between attempts; together they outlast the one-minute window of the Gmail quota. */
	private const BatchPauses = [0.5, 1, 2, 4, 8, 16, 32, 32];

	/** Most messages one bulk change may touch */
	private const MaxBulkMessages = 10_000;
	private const SampleSize = 5;

	/** Limits of Gmail for one call of messages.list and messages.batchModify */
	private const MaxListPage = 500;
	private const MaxModifiedIds = 1000;

	/** Headers parsed by splitAddressList() */
	private const AddressHeaders = ['from', 'to', 'cc', 'reply-to'];

	private ?string $myAddress = null;

	/** @var ?list<string> */
	private ?array $myAddresses = null;


	public function __construct(
		private readonly Gmail $service,
		private readonly string $userId = 'me',
		private readonly Unsubscriber $unsubscriber = new Unsubscriber,
	) {
	}


	/**
	 * Lightweight search over threads (same query syntax as Gmail web UI).
	 * Returns metadata of the latest message in each thread, unsent drafts aside, and the senders still awaiting a reply;
	 * does NOT fetch full bodies. Pass `nextPageToken` from a previous response back as `$pageToken` to continue.
	 * @return array{threads: list<array{threadId: string, subject: string, sender: Recipient, date: \DateTimeImmutable, snippet: string, messageCount: int, labelIds: string[], awaitingReplyFrom: list<Recipient>}>, nextPageToken: ?string}
	 */
	public function searchThreads(string $query, int $pageSize = 20, ?string $pageToken = null): array
	{
		$params = ['q' => $query, 'maxResults' => $pageSize];
		if ($pageToken !== null) {
			$params['pageToken'] = $pageToken;
		}
		$response = $this->service->users_threads->listUsersThreads($this->userId, $params);
		$nextPageToken = $response->getNextPageToken() ?: null;

		$stubs = $response->getThreads() ?? [];
		if (!$stubs) {
			return ['threads' => [], 'nextPageToken' => $nextPageToken];
		}

		// listUsersThreads returns only IDs and snippets; batch the metadata fetches.
		$responses = $this->fetchBatch(
			array_map(fn($stub) => $stub->getId(), $stubs),
			fn(string $id) => $this->service->users_threads->get($this->userId, $id, [
				'format' => 'metadata',
				'metadataHeaders' => ['From', 'To', 'Cc', 'Subject', 'Date'],
			]),
		);

		$result = [];
		foreach ($stubs as $stub) {
			$raw = $responses[$stub->getId()] ?? null;
			if (!$raw instanceof Gmail\Thread) {
				continue;
			}
			$messages = $raw->getMessages();
			$sent = array_filter($messages, fn($message) => !self::isDraft($message->getLabelIds()));
			$last = end($sent) ?: end($messages);
			if ($last === false) {
				continue;
			}
			$headers = self::indexHeaders($last->getPayload()->getHeaders());
			$senders = self::splitAddressList($headers['from'] ?? '');

			$result[] = [
				'threadId' => $raw->getId(),
				'subject' => $headers['subject'] ?? '',
				'sender' => $senders[0] ?? new Recipient(''),
				'date' => (new \DateTimeImmutable)->setTimestamp(intdiv((int) $last->getInternalDate(), 1000)),
				'snippet' => self::decodeSnippet($last->getSnippet()),
				'messageCount' => count($messages),
				'labelIds' => $last->getLabelIds() ?? [],
				'awaitingReplyFrom' => self::findAwaitingReply($messages, $this->getMyAddresses()),
			];
		}
		return ['threads' => $result, 'nextPageToken' => $nextPageToken];
	}


	/**
	 * Senders of messages that no later message of mine addresses in To or Cc; an unsent draft does not count.
	 * A thread of replies to a BCC mass mail holds several of them, while the search shows only the last one.
	 * @param  Gmail\Message[]  $messages  in thread order
	 * @param  list<string>  $myAddresses  lowercase
	 * @return list<Recipient>
	 */
	private static function findAwaitingReply(array $messages, array $myAddresses): array
	{
		$awaiting = [];
		foreach ($messages as $message) {
			if (self::isDraft($message->getLabelIds())) {
				continue;
			}
			$headers = self::indexHeaders($message->getPayload()->getHeaders());
			$sender = self::splitAddressList($headers['from'] ?? '')[0] ?? null;
			if ($sender === null) {
				continue;
			} elseif (!in_array(strtolower($sender->email), $myAddresses, true)) {
				$awaiting[strtolower($sender->email)] = $sender;
			} else {
				foreach (self::splitAddressList(($headers['to'] ?? '') . ',' . ($headers['cc'] ?? '')) as $recipient) {
					unset($awaiting[strtolower($recipient->email)]);
				}
			}
		}
		return array_values($awaiting);
	}


	/** @param ?string[] $labelIds */
	private static function isDraft(?array $labelIds): bool
	{
		return in_array('DRAFT', $labelIds ?? [], true);
	}


	/**
	 * Lightweight list of all drafts (same query syntax as Gmail web UI; empty query returns all).
	 * Returns metadata only — full bodies are not exposed by this method.
	 *
	 * No pagination: Gmail's drafts.list caps at 500 per call and a typical mailbox
	 * holds at most a handful, so a single call is enough.
	 * @return list<array{draftId: string, messageId: string, threadId: string, subject: string, to: list<string>, date: \DateTimeImmutable, snippet: string}>
	 */
	public function listDrafts(string $query = ''): array
	{
		$params = ['maxResults' => 500];
		if ($query !== '') {
			$params['q'] = $query;
		}
		$response = $this->service->users_drafts->listUsersDrafts($this->userId, $params);

		$stubs = $response->getDrafts() ?? [];
		if (!$stubs) {
			return [];
		}

		// drafts.list returns only IDs; batch the metadata fetches.
		$responses = $this->fetchBatch(
			array_map(fn($stub) => $stub->getId(), $stubs),
			fn(string $id) => $this->service->users_drafts->get($this->userId, $id, ['format' => 'metadata']),
		);

		$result = [];
		foreach ($stubs as $stub) {
			$raw = $responses[$stub->getId()] ?? null;
			if (!$raw instanceof Gmail\Draft) {
				continue;
			}
			$msg = $raw->getMessage();
			$headers = self::indexHeaders($msg->getPayload()->getHeaders());

			$result[] = [
				'draftId' => $raw->getId(),
				'messageId' => $msg->getId(),
				'threadId' => $msg->getThreadId(),
				'subject' => $headers['subject'] ?? '',
				'to' => self::extractEmails(self::splitAddressList($headers['to'] ?? '')),
				'date' => (new \DateTimeImmutable)->setTimestamp(intdiv((int) $msg->getInternalDate(), 1000)),
				'snippet' => self::decodeSnippet($msg->getSnippet()),
			];
		}
		return $result;
	}


	/**
	 * Fetches a thread at the given format ('full' or 'metadata'). With 'metadata',
	 * Gmail returns headers + label IDs but no body data and no nested parts content,
	 * so Message bodies and attachments come back as null/empty — sufficient for
	 * reply-header derivation.
	 */
	public function fetchThread(string $threadId, string $format = 'full'): Thread
	{
		$raw = $this->service->users_threads->get($this->userId, $threadId, [
			'format' => $format,
		]);

		$messages = [];
		foreach ($raw->getMessages() as $msg) {
			$messages[] = $this->parseMessage($msg);
		}
		return new Thread($raw->getId(), $messages);
	}


	/**
	 * Fetches the current labels of many threads, which are those of the latest message outside Trash and Spam.
	 * A thread with no such message, or one deleted for good, has null.
	 * @param  string[]  $threadIds
	 * @return array<string, ?string[]>  keyed by thread ID
	 */
	public function fetchThreadLabels(array $threadIds): array
	{
		$responses = self::collectBatch($threadIds, fn(array $ids) => array_map(
			fn($response) => $response instanceof GoogleException && $response->getCode() === 404
				? new Gmail\Thread
				: $response,
			$this->executeBatch($ids, fn(string $id) => $this->service->users_threads->get($this->userId, $id, ['format' => 'minimal'])),
		));

		$result = [];
		foreach ($responses as $id => $thread) {
			if ($thread instanceof Gmail\Thread) {
				$result[$id] = null;
				foreach ($thread->getMessages() ?: [] as $message) {
					$labels = $message->getLabelIds() ?: [];
					if (!array_intersect($labels, ['TRASH', 'SPAM'])) {
						$result[$id] = $labels;
					}
				}
			}
		}
		return $result;
	}


	/**
	 * Saves a built MailMessage as a Gmail draft. Pass $threadId to attach the draft
	 * to an existing thread (e.g. a reply); leave null for a standalone draft.
	 * @return string  draft ID
	 */
	public function saveDraft(MailMessage $mail, ?string $threadId = null): string
	{
		return $this->service->users_drafts->create($this->userId, $this->buildDraft($mail, $threadId))->getId();
	}


	/**
	 * Overwrites an existing draft with a freshly built MailMessage. Pass $threadId to keep the draft
	 * attached to its thread (a reply draft); null for a standalone draft. Returns the (unchanged) draft ID.
	 */
	public function updateDraft(string $draftId, MailMessage $mail, ?string $threadId = null): string
	{
		return $this->service->users_drafts->update($this->userId, $draftId, $this->buildDraft($mail, $threadId))->getId();
	}


	private function buildDraft(MailMessage $mail, ?string $threadId): Gmail\Draft
	{
		$message = new Gmail\Message;
		$message->setRaw(self::base64UrlEncode($mail->generateMessage()));
		if ($threadId !== null) {
			$message->setThreadId($threadId);
		}

		$draft = new Gmail\Draft;
		$draft->setMessage($message);
		return $draft;
	}


	/**
	 * Returns the ID of the thread message the draft answers, matched by its In-Reply-To header,
	 * or null when it answers none of them.
	 */
	public function findRepliedMessageId(string $draftId, string $threadId): ?string
	{
		$draft = $this->service->users_drafts->get($this->userId, $draftId, ['format' => 'metadata']);
		$inReplyTo = self::indexHeaders($draft->getMessage()->getPayload()->getHeaders())['in-reply-to'] ?? null;
		if ($inReplyTo === null) {
			return null;
		}

		foreach ($this->fetchThread($threadId, 'metadata')->messages as $message) {
			if ($message->messageIdHeader === $inReplyTo) {
				return $message->id;
			}
		}
		return null;
	}


	/**
	 * Sends an existing draft.
	 * @return string  message ID of the sent message
	 */
	public function sendDraft(string $draftId): string
	{
		$draft = new Gmail\Draft;
		$draft->setId($draftId);
		$sent = $this->service->users_drafts->send($this->userId, $draft);
		return $sent->getId();
	}


	/**
	 * Deletes a draft permanently. A 404 (draft already gone) is treated as success
	 * so the operation is idempotent and matches the tool's idempotentHint.
	 */
	public function deleteDraft(string $draftId): void
	{
		try {
			$this->service->users_drafts->delete($this->userId, $draftId);
		} catch (GoogleException $e) {
			if ($e->getCode() !== 404) {
				throw $e;
			}
		}
	}


	/**
	 * Sends a reply into the thread immediately, answering the message $messageId (default the last one).
	 * @param list<array{filename: string, path: string}> $attachments
	 * @return string  message ID
	 */
	public function sendReply(
		string $threadId,
		string $body,
		array $attachments = [],
		?string $messageId = null,
		?string $htmlBody = null,
	): string
	{
		$mail = $this->createReplyMessage($threadId, $body, $attachments, $messageId, $htmlBody);

		$message = new Gmail\Message;
		$message->setRaw(self::base64UrlEncode($mail->generateMessage()));
		$message->setThreadId($threadId);

		$sent = $this->service->users_messages->send($this->userId, $message);
		return $sent->getId();
	}


	/**
	 * Moves a thread to Trash (recoverable for ~30 days, after which Gmail purges it).
	 */
	public function trashThread(string $threadId): void
	{
		$this->service->users_threads->trash($this->userId, $threadId);
	}


	/**
	 * Restores a thread from Trash back to where its labels place it.
	 */
	public function untrashThread(string $threadId): void
	{
		$this->service->users_threads->untrash($this->userId, $threadId);
	}


	/**
	 * @return list<array{id: string, name: string, type: string}>
	 */
	public function listLabels(): array
	{
		$response = $this->service->users_labels->listUsersLabels($this->userId);
		$result = [];
		foreach ($response->getLabels() ?? [] as $label) {
			$result[] = [
				'id' => $label->getId(),
				'name' => $label->getName(),
				'type' => $label->getType() ?? 'user',
			];
		}
		return $result;
	}


	/**
	 * Creates a user label; a slash in the name nests it under another one.
	 * @return string  label ID
	 */
	public function createLabel(string $name): string
	{
		if (trim($name) === '') {
			throw new \InvalidArgumentException('Label name must not be empty.');
		}
		$label = new Gmail\Label;
		$label->setName(trim($name));
		return $this->service->users_labels->create($this->userId, $label)->getId();
	}


	/**
	 * @param string[] $add
	 * @param string[] $remove
	 */
	public function modifyThreadLabels(string $threadId, array $add = [], array $remove = []): void
	{
		$request = new Gmail\ModifyThreadRequest;
		if ($add) {
			$request->setAddLabelIds($add);
		}
		if ($remove) {
			$request->setRemoveLabelIds($remove);
		}
		$this->service->users_threads->modify($this->userId, $threadId, $request);
	}


	/**
	 * @param string[] $add
	 * @param string[] $remove
	 */
	public function modifyMessageLabels(string $messageId, array $add = [], array $remove = []): void
	{
		$request = new Gmail\ModifyMessageRequest;
		if ($add) {
			$request->setAddLabelIds($add);
		}
		if ($remove) {
			$request->setRemoveLabelIds($remove);
		}
		$this->service->users_messages->modify($this->userId, $messageId, $request);
	}


	/**
	 * Counts the messages matching the query and returns metadata of the newest few, to be checked
	 * before modifyMessages() or trashMessages(). With `limitReached` there are more than `count` of them.
	 * @return array{count: int, limitReached: bool, sample: list<array{messageId: string, date: \DateTimeImmutable, sender: Recipient, subject: string}>}
	 */
	public function previewMessages(string $query): array
	{
		[$ids, $limitReached] = $this->findMessageIds($query, self::MaxBulkMessages);
		$sample = [];
		foreach ($this->fetchMessageHeaders(array_slice($ids, 0, self::SampleSize), ['From', 'Subject']) as $message) {
			$headers = self::indexHeaders($message->getPayload()->getHeaders());
			$sample[] = [
				'messageId' => $message->getId(),
				'date' => self::getDate($message),
				'sender' => self::splitAddressList($headers['from'] ?? '')[0] ?? new Recipient(''),
				'subject' => $headers['subject'] ?? '',
			];
		}
		return ['count' => count($ids), 'limitReached' => $limitReached, 'sample' => $sample];
	}


	/**
	 * Changes labels of all messages matching the query. Changes nothing when more of them match than
	 * $expectedCount, the count returned by previewMessages(), or than one call may touch.
	 * @param string[] $add
	 * @param string[] $remove
	 * @return int  number of changed messages
	 */
	public function modifyMessages(string $query, int $expectedCount, array $add = [], array $remove = []): int
	{
		if (!$add && !$remove) {
			throw new \InvalidArgumentException('No label to add or remove.');
		}

		// all IDs are listed before the first change, because a change affects what the query matches
		[$ids, $limitReached] = $this->findMessageIds($query, self::MaxBulkMessages);
		if ($limitReached) {
			throw new Exception(sprintf(
				'More than %d messages match, nothing was changed. Split the query, e.g. by before: and after:.',
				self::MaxBulkMessages,
			));
		} elseif (count($ids) > $expectedCount) {
			throw new Exception(sprintf(
				'%d messages match, more than the expected %d, nothing was changed. Preview the query again.',
				count($ids),
				$expectedCount,
			));
		}

		$done = 0;
		foreach (array_chunk($ids, self::MaxModifiedIds) as $chunk) {
			$request = new Gmail\BatchModifyMessagesRequest;
			$request->setIds($chunk);
			if ($add) {
				$request->setAddLabelIds($add);
			}
			if ($remove) {
				$request->setRemoveLabelIds($remove);
			}
			try {
				$this->service->users_messages->batchModify($this->userId, $request);
			} catch (GoogleException|GuzzleException $e) {
				throw $done === 0
					? $e
					: new Exception(
						sprintf(
							'At least %d of %d messages were changed, then the request failed: %s',
							$done,
							count($ids),
							($e instanceof GoogleException ? $e->getErrors()[0]['message'] ?? null : null) ?? $e->getMessage(),
						),
						0,
						$e,
					);
			}
			$done += count($chunk);
		}
		return $done;
	}


	/**
	 * Moves all messages matching the query to Trash, under the same conditions as modifyMessages().
	 * @return int  number of trashed messages
	 */
	public function trashMessages(string $query, int $expectedCount): int
	{
		return $this->modifyMessages($query, $expectedCount, add: ['TRASH']);
	}


	/**
	 * Groups messages matching the query by sender, the most frequent first, and finds how to unsubscribe from each.
	 * `messageId` is the latest message offering a way to unsubscribe, or the latest one when none does.
	 * With `limitReached` more than $maxMessages match and only the newest ones were scanned.
	 * @return array{scannedCount: int, limitReached: bool, senders: list<array{sender: Recipient, messageCount: int, unreadCount: int, lastDate: \DateTimeImmutable, messageId: string, unsubscribe: string, host: ?string}>}
	 */
	public function listSubscriptions(string $query, int $maxMessages = 500): array
	{
		[$ids, $limitReached] = $this->findMessageIds($query, $maxMessages);
		$messages = $this->fetchMessageHeaders($ids, ['From', ...Unsubscriber::Headers]);
		return [
			'scannedCount' => count($messages),
			'limitReached' => $limitReached,
			'senders' => self::groupBySender($messages),
		];
	}


	/**
	 * @param  Gmail\Message[]  $messages
	 * @return list<array{sender: Recipient, messageCount: int, unreadCount: int, lastDate: \DateTimeImmutable, messageId: string, unsubscribe: string, host: ?string}>
	 */
	private static function groupBySender(array $messages): array
	{
		usort($messages, fn($a, $b) => (int) $b->getInternalDate() <=> (int) $a->getInternalDate());
		$groups = [];
		foreach ($messages as $message) {
			$headers = $message->getPayload()->getHeaders();
			$sender = self::splitAddressList(self::indexHeaders($headers)['from'] ?? '')[0] ?? new Recipient('');
			$group = &$groups[strtolower($sender->email)];
			$group ??= [
				'sender' => $sender,
				'messageCount' => 0,
				'unreadCount' => 0,
				'lastDate' => self::getDate($message),
				'messageId' => $message->getId(),
				'unsubscribe' => Unsubscriber::None,
				'host' => null,
			];
			$group['messageCount']++;
			$group['unreadCount'] += (int) in_array('UNREAD', $message->getLabelIds() ?: [], true);
			if ($group['unsubscribe'] === Unsubscriber::None) {
				$way = Unsubscriber::findWay($headers);
				if ($way['unsubscribe'] !== Unsubscriber::None) {
					$group = ['messageId' => $message->getId()] + $way + $group;
				}
			}
			unset($group);
		}
		usort($groups, fn($a, $b) => $b['messageCount'] <=> $a['messageCount']);
		return $groups;
	}


	/**
	 * Unsubscribes from the mailing the message belongs to by the one-click way, the only one that needs
	 * neither a web page nor sending a mail.
	 * @return array{sender: Recipient, host: string}  host that accepted the request
	 */
	public function unsubscribe(string $messageId): array
	{
		$message = $this->service->users_messages->get($this->userId, $messageId, [
			'format' => 'metadata',
			'metadataHeaders' => ['From', ...Unsubscriber::Headers],
		]);
		$headers = $message->getPayload()->getHeaders();
		$host = $this->unsubscriber->unsubscribe($headers);
		return [
			'sender' => self::splitAddressList(self::indexHeaders($headers)['from'] ?? '')[0] ?? new Recipient(''),
			'host' => $host,
		];
	}


	/**
	 * @return array{list<string>, bool}  [IDs from the newest, whether more than $limit messages match]
	 */
	private function findMessageIds(string $query, int $limit): array
	{
		if (trim($query) === '') {
			throw new \InvalidArgumentException('query must not be empty.');
		}

		$ids = [];
		$pageToken = null;
		do {
			$params = ['q' => $query, 'maxResults' => min(self::MaxListPage, $limit + 1 - count($ids))];
			if ($pageToken !== null) {
				$params['pageToken'] = $pageToken;
			}
			$response = $this->service->users_messages->listUsersMessages($this->userId, $params);
			foreach ($response->getMessages() ?: [] as $stub) {
				$ids[] = $stub->getId();
			}
			$ids = array_values(array_unique($ids)); // mail arriving meanwhile shifts the pages
			$pageToken = $response->getNextPageToken() ?: null;
		} while ($pageToken !== null && count($ids) <= $limit);

		return [array_slice($ids, 0, $limit), count($ids) > $limit];
	}


	/**
	 * @param  string[]  $ids
	 * @param  list<string>  $names  headers to fetch
	 * @return list<Gmail\Message>  in the order of $ids
	 */
	private function fetchMessageHeaders(array $ids, array $names): array
	{
		$responses = $this->fetchBatch(
			$ids,
			fn(string $id) => $this->service->users_messages->get($this->userId, $id, [
				'format' => 'metadata',
				'metadataHeaders' => $names,
			]),
		);
		$messages = [];
		foreach ($ids as $id) {
			if (($responses[$id] ?? null) instanceof Gmail\Message) {
				$messages[] = $responses[$id];
			}
		}
		return $messages;
	}


	private static function getDate(Gmail\Message $message): \DateTimeImmutable
	{
		return (new \DateTimeImmutable)->setTimestamp(intdiv((int) $message->getInternalDate(), 1000));
	}


	/**
	 * Returns filters with their criteria as Gmail names them; a criterion not set is left out.
	 * @return list<array{filterId: string, criteria: array<string, mixed>, addLabelIds: list<string>, removeLabelIds: list<string>, forward: ?string}>
	 */
	public function listFilters(): array
	{
		$response = $this->explainMissingScope(
			fn() => $this->service->users_settings_filters->listUsersSettingsFilters($this->userId),
		);
		$result = [];
		foreach ($response->getFilter() ?: [] as $filter) {
			$data = json_decode(json_encode($filter->toSimpleObject(), JSON_THROW_ON_ERROR), associative: true);
			$result[] = [
				'filterId' => $filter->getId(),
				'criteria' => $data['criteria'] ?? [],
				'addLabelIds' => $data['action']['addLabelIds'] ?? [],
				'removeLabelIds' => $data['action']['removeLabelIds'] ?? [],
				'forward' => $data['action']['forward'] ?? null,
			];
		}
		return $result;
	}


	/**
	 * Creates a filter that changes labels of the mail arriving from now on.
	 * @param array{from?: string, to?: string, subject?: string, query?: string, negatedQuery?: string} $criteria
	 * @param string[] $addLabelIds
	 * @param string[] $removeLabelIds
	 * @return string  filter ID
	 */
	public function createFilter(array $criteria, array $addLabelIds = [], array $removeLabelIds = []): string
	{
		$criteria = array_filter($criteria, fn(string $value) => trim($value) !== '');
		if (!array_diff_key($criteria, ['negatedQuery' => true])) {
			throw new \InvalidArgumentException('A filter needs from, to, subject or query; negatedQuery alone would match nearly all mail.');
		} elseif (!$addLabelIds && !$removeLabelIds) {
			throw new \InvalidArgumentException('A filter needs a label to add or remove.');
		}

		$action = new Gmail\FilterAction;
		if ($addLabelIds) {
			$action->setAddLabelIds($addLabelIds);
		}
		if ($removeLabelIds) {
			$action->setRemoveLabelIds($removeLabelIds);
		}
		$filter = new Gmail\Filter;
		$filter->setCriteria(new Gmail\FilterCriteria($criteria));
		$filter->setAction($action);
		return $this->explainMissingScope(
			fn() => $this->service->users_settings_filters->create($this->userId, $filter)->getId(),
		);
	}


	public function deleteFilter(string $filterId): void
	{
		$this->explainMissingScope(
			fn() => $this->service->users_settings_filters->delete($this->userId, $filterId),
		);
	}


	/**
	 * Runs a request needing the optional scope of filters. Authentication does not insist on that scope,
	 * so a token without it fails only here.
	 * @template T
	 * @param  \Closure(): T  $request
	 * @return T
	 */
	private function explainMissingScope(\Closure $request): mixed
	{
		try {
			return $request();
		} catch (GoogleException $e) {
			$missing = $e->getCode() === 403 && (
				($e->getErrors()[0]['reason'] ?? null) === 'insufficientPermissions'
				|| str_contains($e->getMessage(), 'ACCESS_TOKEN_SCOPE_INSUFFICIENT')
			);
			throw $missing
				? new AuthException(
					'Gmail filters need the scope ' . Gmail::GMAIL_SETTINGS_BASIC
					. ', which the stored token does not have; re-run `php demo/authenticate.php` to grant it.',
					0,
					$e,
				)
				: $e;
		}
	}


	public function getMyAddress(): string
	{
		// Cached for the lifetime of this Manager: address is immutable for a given userId.
		return $this->myAddress ??= $this->service->users->getProfile($this->userId)->getEmailAddress();
	}


	/**
	 * Returns lowercase addresses the user sends mail from: that of the account and the verified aliases.
	 * @return list<string>
	 */
	public function getMyAddresses(): array
	{
		if ($this->myAddresses === null) {
			$this->myAddresses = [];
			foreach ($this->service->users_settings_sendAs->listUsersSettingsSendAs($this->userId)->getSendAs() as $alias) {
				if ($alias->getVerificationStatus() !== 'pending') {
					$this->myAddresses[] = strtolower($alias->getSendAsEmail());
				}
			}
		}
		return $this->myAddresses;
	}


	/**
	 * Builds a Nette\Mail\Message reply for the given thread: subject (Re: prefix),
	 * To/Cc, In-Reply-To and References are derived from the message $messageId, or from
	 * the last message when null; the user's own addresses are stripped from Cc.
	 * @param list<array{filename: string, path: string}> $attachments
	 * @param ?string $htmlBody  as in createMessage()
	 */
	public function createReplyMessage(
		string $threadId,
		string $body,
		array $attachments,
		?string $messageId = null,
		?string $htmlBody = null,
	): MailMessage
	{
		// metadata-only fetch: we need headers (From/To/Cc/Subject/Message-Id/References), not bodies
		$thread = $this->fetchThread($threadId, 'metadata');
		$original = $this->findReplyTarget($thread, $messageId);

		$myAddresses = $this->getMyAddresses();
		// Whom to address. Reply-To wins when present. Otherwise reply to the sender — EXCEPT when the
		// message is our own (we sent it), where Gmail addresses the original recipients instead;
		// replying "to the sender" there would just mail ourselves.
		$fromMe = in_array(strtolower($original->sender->email), $myAddresses, true);
		$tos = match (true) {
			$original->replyToRecipients !== [] => self::extractEmails($original->replyToRecipients),
			$fromMe => self::extractEmails($original->toRecipients),
			default => self::extractEmails([$original->sender]),
		};
		if ($tos === []) {
			// our own message with no To (Bcc-only) leaves nobody to address the reply to
			throw new Exception("Cannot determine reply recipients: message $original->id in thread $thread->id has no usable To or Reply-To address.");
		}
		$ccs = array_values(array_udiff(
			self::extractEmails([...$original->toRecipients, ...$original->ccRecipients]),
			$tos,
			$myAddresses,
			strcasecmp(...),
		));

		$mail = self::createMessage(
			$tos,
			preg_match('/^re:\s/i', $original->subject) ? $original->subject : 'Re: ' . $original->subject,
			$body,
			$ccs,
			[],
			$attachments,
			$htmlBody,
		);
		if ($original->messageIdHeader !== null) {
			$mail->setHeader('In-Reply-To', $original->messageIdHeader);
			$mail->setHeader('References', trim(($original->referencesHeader ?? '') . ' ' . $original->messageIdHeader));
		}
		return $mail;
	}


	/**
	 * Returns the message $messageId of the thread, or its last message that is not a draft when null.
	 */
	private function findReplyTarget(Thread $thread, ?string $messageId): Message
	{
		if ($messageId === null) {
			$candidates = array_filter($thread->messages, fn(Message $m) => !self::isDraft($m->labelIds));
			return end($candidates) ?: throw new Exception("Thread $thread->id has no message to reply to.");
		}
		foreach ($thread->messages as $message) {
			if ($message->id === $messageId) {
				return $message;
			}
		}
		throw new \InvalidArgumentException("Message $messageId is not in thread $thread->id.");
	}


	/**
	 * Builds a Nette\Mail\Message with recipients, subject, body and attachments.
	 * Nette handles MIME structure, encoding, RFC 2047 header encoding, line folding
	 * and CRLF sanitation.
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<string> $bcc
	 * @param list<array{filename: string, path: string}> $attachments
	 * @param ?string $htmlBody  Optional HTML body. When given, it is sent as text/html and $body is the
	 *   text/plain alternative; pass $body = '' to let Nette derive the plaintext from the HTML.
	 */
	public static function createMessage(
		array $to,
		string $subject,
		string $body,
		array $cc,
		array $bcc,
		array $attachments,
		?string $htmlBody = null,
	): MailMessage
	{
		if (!$to) {
			throw new Exception('At least one "to" recipient is required.');
		}
		$mail = new MailMessage;
		$mail->setBody($body);
		if ($htmlBody !== null && $htmlBody !== '') {
			// setHtmlBody keeps the plaintext set above as the text/plain alternative; if $body was ''
			// it derives one from the HTML. basePath is null so no local-image embedding is attempted.
			$mail->setHtmlBody($htmlBody);
		}
		$totalBytes = 0;
		foreach ($attachments as $att) {
			// pre-check via filesize() so a single oversize file can't be slurped fully into RAM before the cap throws
			$size = @filesize($att['path']); // @ is escalated to exception
			if ($size === false) {
				throw new Exception("Attachment is not a readable file: {$att['path']}");
			}
			$totalBytes += $size;
			if ($totalBytes > self::MaxAttachmentBytes) {
				throw new Exception(sprintf(
					'Total attachment size exceeds %d MB limit (Gmail caps the encoded message at 25 MB).',
					intdiv(self::MaxAttachmentBytes, 1024 * 1024),
				));
			}
			$mail->addAttachment($att['filename'], FileSystem::read($att['path']));
		}
		foreach ($to as $email) {
			$mail->addTo($email);
		}
		foreach ($cc as $email) {
			$mail->addCc($email);
		}
		foreach ($bcc as $email) {
			$mail->addBcc($email);
		}
		$mail->setSubject($subject);
		return $mail;
	}


	/**
	 * Fetches one resource per ID in batches.
	 * @param  string[]  $ids
	 * @param  \Closure(string): mixed  $request  builds the request of one ID
	 * @return array<string, mixed>  responses keyed by ID
	 */
	private function fetchBatch(array $ids, \Closure $request): array
	{
		return self::collectBatch($ids, fn(array $chunk) => $this->executeBatch($chunk, $request));
	}


	/**
	 * Gmail runs the requests of one batch concurrently and refuses some of a larger one as too many
	 * concurrent requests, so the IDs go in small batches and the refused ones again after a pause.
	 * The pauses grow while a whole batch is refused, which is what an exhausted quota looks like.
	 * @param  string[]  $ids
	 * @param  \Closure(list<string>): array<string, mixed>  $execute  responses of one batch keyed by ID
	 * @param  ?\Closure(float): void  $sleep  waits given seconds
	 * @return array<string, mixed>
	 */
	private static function collectBatch(array $ids, \Closure $execute, ?\Closure $sleep = null): array
	{
		$sleep ??= static fn(float $seconds) => usleep((int) ($seconds * 1_000_000));
		$ids = array_values($ids);
		$responses = [];
		$attempt = 0;
		while ($ids) {
			$chunk = array_splice($ids, 0, self::BatchSize);
			$refused = [];
			foreach ($execute($chunk) as $id => $response) {
				if (!$response instanceof GoogleException) {
					$responses[$id] = $response;
				} elseif (self::isRateLimit($response)) {
					$refused[] = (string) $id; // a numeric ID became an integer key
				} else {
					throw $response;
				}
			}

			if (count($refused) < count($chunk)) {
				$attempt = 0;
			}
			if ($refused) {
				$ids = [...$refused, ...$ids];
				$sleep(self::BatchPauses[$attempt++] ?? throw new Exception(sprintf(
					'Gmail keeps refusing requests as too many even after %d seconds of waiting, %d of them remain. Try again later or ask for fewer items.',
					array_sum(self::BatchPauses),
					count($ids),
				)));
			}
		}
		return $responses;
	}


	private static function isRateLimit(GoogleException $e): bool
	{
		$reason = $e->getErrors()[0]['reason'] ?? null;
		return $e->getCode() === 429 || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded'], true);
	}


	/**
	 * setUseBatch flips global state on the underlying Google\Client; the try/finally keeps the flag
	 * balanced even when $request or execute() throws. Safe in single-threaded PHP, NOT safe when the
	 * same Client is shared across concurrent requests (swoole/parallel transports).
	 * @param  list<string>  $ids
	 * @param  \Closure(string): mixed  $request
	 * @return array<string, mixed>  responses keyed by ID; an entry may be a GoogleException
	 */
	private function executeBatch(array $ids, \Closure $request): array
	{
		$client = $this->service->getClient();
		$client->setUseBatch(true);
		try {
			$batch = $this->service->createBatch();
			foreach ($ids as $id) {
				$batch->add($request($id), $id);
			}
			$responses = $batch->execute();
		} finally {
			$client->setUseBatch(false);
		}

		$result = [];
		foreach ($ids as $id) {
			$result[$id] = $responses['response-' . $id] ?? null;
		}
		return $result;
	}


	private function parseMessage(Gmail\Message $msg): Message
	{
		$payload = $msg->getPayload();
		$headers = self::indexHeaders($payload->getHeaders());
		$senders = self::splitAddressList($headers['from'] ?? '');

		[$plain, $html] = self::extractBodies($payload);

		return new Message(
			id: $msg->getId(),
			date: (new \DateTimeImmutable)->setTimestamp(intdiv((int) $msg->getInternalDate(), 1000)),
			sender: $senders[0] ?? new Recipient(''),
			toRecipients: self::splitAddressList($headers['to'] ?? ''),
			ccRecipients: self::splitAddressList($headers['cc'] ?? ''),
			replyToRecipients: self::splitAddressList($headers['reply-to'] ?? ''),
			subject: $headers['subject'] ?? '',
			snippet: self::decodeSnippet($msg->getSnippet()),
			plaintextBody: $plain,
			htmlBody: $html,
			messageIdHeader: $headers['message-id'] ?? null,
			referencesHeader: $headers['references'] ?? null,
			labelIds: $msg->getLabelIds() ?? [],
			attachments: self::extractAttachments($payload, $html ?? ''),
		);
	}


	/**
	 * Walks the MIME tree and returns metadata for parts that carry an attachmentId.
	 * Inline parts displayed by the HTML body (embedded images) are skipped; the others are kept,
	 * because Apple Mail marks as inline even an attached PDF.
	 * @return list<array{attachmentId: string, filename: string, mimeType: string, sizeBytes: int}>
	 */
	private static function extractAttachments(Gmail\MessagePart $part, string $html): array
	{
		$result = [];
		foreach (self::walkParts($part) as $p) {
			$body = $p->getBody();
			$attachmentId = $body?->getAttachmentId();
			$filename = $p->getFilename();
			if (!$attachmentId || !$filename) {
				continue;
			}
			$headers = self::indexHeaders($p->getHeaders());
			$contentId = trim($headers['content-id'] ?? '', '<> ');
			if (
				stripos(ltrim($headers['content-disposition'] ?? ''), 'inline') === 0
				&& $contentId !== ''
				&& str_contains($html, "cid:$contentId")
			) {
				continue;
			}
			$result[] = [
				'attachmentId' => $attachmentId,
				'filename' => $filename,
				'mimeType' => $p->getMimeType(),
				'sizeBytes' => (int) $body->getSize(),
			];
		}
		return $result;
	}


	/**
	 * Downloads attachment bytes by message + attachment ID.
	 */
	public function getAttachment(string $messageId, string $attachmentId): string
	{
		$attachment = $this->service->users_messages_attachments->get($this->userId, $messageId, $attachmentId);
		return self::base64UrlDecode($attachment->getData());
	}


	/**
	 * Converts an HTML body to readable plain text, for messages that ship HTML only. Delegates to
	 * Nette\Mail\HtmlComposer::htmlToText (the same converter nette uses to build the text alternative
	 * of an HTML mail — it drops script/style, renders <a href> as "text <url>", separates table cells
	 * and breaks paragraphs/headings/list items/<br>) after a tiny pre-pass turning <div> boundaries
	 * into <br>, since HtmlComposer does not break on <div> and Gmail wraps every visual line in one.
	 * The point is to spare the model a raw-HTML round-trip (and the tokens of embedded CSS), not to
	 * reproduce the layout. Output is forced to valid UTF-8.
	 */
	public static function htmlToPlainText(string $html): string
	{
		$html = preg_replace('#</?div\b[^>]*>#i', '<br>', $html);
		return Strings::fixEncoding(HtmlComposer::htmlToText($html));
	}


	/**
	 * Returns decoded values keyed by lowercase name; address lists stay encoded for splitAddressList().
	 * @param Gmail\MessagePartHeader[] $headers
	 * @return array<string, string>
	 */
	private static function indexHeaders(array $headers): array
	{
		$result = [];
		foreach ($headers as $h) {
			$name = strtolower($h->getName());
			$result[$name] = in_array($name, self::AddressHeaders, true)
				? $h->getValue()
				: self::decodeHeader($h->getValue());
		}
		return $result;
	}


	/**
	 * Decodes RFC 2047 encoded-words (e.g. `=?UTF-8?B?...?=` in Subject or a display name) to plain
	 * UTF-8. Gmail returns headers verbatim, so without this a non-ASCII subject or sender name would
	 * reach the model still encoded. A header with no encoded-word is returned unchanged (ASCII
	 * Message-Id/References/Date are unaffected). The result is forced to valid UTF-8 so a mislabeled
	 * charset can't produce a string that later breaks json_encode.
	 */
	private static function decodeHeader(string $value): string
	{
		if (!str_contains($value, '=?')) {
			return $value;
		}
		$decoded = mb_decode_mimeheader($value);
		return Strings::fixEncoding($decoded);
	}


	/**
	 * Gmail returns the snippet, unlike headers and bodies, escaped for HTML.
	 */
	private static function decodeSnippet(?string $snippet): string
	{
		return html_entity_decode($snippet ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}


	/**
	 * Joins the parts a body may be split into, as Apple Mail does around an attachment. Attached files
	 * and messages count only when the message has no text of its own.
	 * @return array{?string, ?string}  [plaintext, html]
	 */
	private static function extractBodies(Gmail\MessagePart $part): array
	{
		$plain = $html = [];
		foreach ([false, true] as $attached) {
			foreach (self::walkParts($part, $attached) as $p) {
				$data = $p->getBody()?->getData();
				if (!$data) {
					continue;
				}
				$mimeType = $p->getMimeType();
				if ($mimeType === 'text/plain') {
					$plain[] = self::decodeTextPart($p, $data);
				} elseif ($mimeType === 'text/html') {
					$html[] = self::decodeTextPart($p, $data);
				}
			}
			if ($plain || $html) {
				break;
			}
		}
		return [
			$plain ? implode("\n", $plain) : null,
			$html ? implode("\n", $html) : null,
		];
	}


	/**
	 * Decodes a text part's base64url data to a UTF-8 string, honoring the part's declared charset.
	 * Older mail is often ISO-8859-2 / windows-1250 (typical for Czech); left as raw bytes those would
	 * either display as mojibake or, worse, make json_encode of the whole MCP response fail. The result
	 * is always valid UTF-8: converted from the declared charset when known, then run through
	 * Strings::fixEncoding as a final guard against mislabeled or corrupt input. Non-ASCII bytes
	 * that are valid UTF-8 stay as they are: Exchange labels UTF-8 bodies windows-1250 or
	 * ISO-8859-2, while real text in 8-bit charsets practically never forms valid UTF-8.
	 */
	private static function decodeTextPart(Gmail\MessagePart $part, string $data): string
	{
		$bytes = self::base64UrlDecode($data);
		$charset = self::partCharset($part);
		if (
			$charset !== null
			&& !in_array(strtoupper($charset), ['UTF-8', 'US-ASCII', 'ASCII'], true)
			&& (mb_check_encoding($bytes, 'ASCII') || !mb_check_encoding($bytes, 'UTF-8'))
		) {
			try {
				$converted = mb_convert_encoding($bytes, 'UTF-8', $charset);
				if (is_string($converted)) {
					return Strings::fixEncoding($converted);
				}
			} catch (\ValueError) {
				// charset unknown to mbstring (e.g. some windows-* aliases) — try iconv before giving up
				$converted = @iconv($charset, 'UTF-8//IGNORE', $bytes); // @ an unsupported charset triggers a warning
				if ($converted !== false) {
					return $converted;
				}
			}
		}
		return Strings::fixEncoding($bytes);
	}


	/**
	 * Reads the charset parameter from a part's Content-Type header (e.g. `text/plain; charset="…"`),
	 * or null when none is declared.
	 */
	private static function partCharset(Gmail\MessagePart $part): ?string
	{
		foreach ($part->getHeaders() as $h) {
			if (strcasecmp($h->getName(), 'Content-Type') === 0) {
				return preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $h->getValue(), $m) ? $m[1] : null;
			}
		}
		return null;
	}


	/**
	 * @param bool $attached  descend into attached files and messages too
	 * @return \Generator<Gmail\MessagePart>
	 */
	private static function walkParts(Gmail\MessagePart $part, bool $attached = true): \Generator
	{
		yield $part;
		foreach ($part->getParts() as $child) {
			if ($attached || !($child->getFilename() || str_starts_with($child->getMimeType(), 'message/'))) {
				yield from self::walkParts($child, $attached);
			}
		}
	}


	/**
	 * @param Recipient[] $recipients
	 * @return list<string>  bare email addresses, deduplicated regardless of case
	 */
	private static function extractEmails(array $recipients): array
	{
		$emails = [];
		foreach ($recipients as $recipient) {
			$emails[strtolower($recipient->email)] ??= $recipient->email;
		}
		unset($emails['']);
		return array_values($emails);
	}


	/**
	 * Parses an RFC 2822 address-list header into Recipient objects.
	 * Splits only on commas outside double-quoted display-name segments. Encoded names are decoded
	 * after the split, because they may hold a comma or even another address.
	 * @return list<Recipient>
	 */
	private static function splitAddressList(string $header): array
	{
		if ($header === '') {
			return [];
		}
		$quoted = substr_count($header, '"') % 2 // the first of an odd number of quotes only closes
			? '(?:^|")[^"]*+"'
			: '"[^"]*+"';
		$result = [];
		foreach (preg_split("/$quoted(*SKIP)(*FAIL)|,/", $header) as $addr) {
			$addr = trim($addr);
			if ($addr === '') {
				continue;
			}
			// (?:.*>)? prevents quadratic time on a long run of <
			if (preg_match('/^((?:.*>)?[^<>\n]*)<([^>]+)>\s*$/', $addr, $m)) {
				$name = trim($m[1], " \t\"");
				$result[] = new Recipient(trim($m[2]), $name === '' ? null : self::decodeHeader($name));
			} else {
				$result[] = new Recipient($addr);
			}
		}
		return $result;
	}


	private static function base64UrlEncode(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}


	private static function base64UrlDecode(string $data): string
	{
		$padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=');
		$decoded = base64_decode($padded, strict: true);
		if ($decoded === false) {
			throw new Exception('Invalid base64url data.');
		}
		return $decoded;
	}
}
