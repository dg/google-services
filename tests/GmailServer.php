<?php declare(strict_types=1);

use DG\Google\Gmail\{Manager, Unsubscriber};
use Google\Service\Gmail;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Promise\{Create, PromiseInterface};
use GuzzleHttp\Psr7\{Message, Request, Response};
use Psr\Http\Message\RequestInterface;


/**
 * Stands in for the Gmail API behind a real Google\Client, so that tests never touch the network.
 */
class GmailServer
{
	/** @var array<string, array{date: int, labelIds: list<string>, headers: list<array{string, string}>}>  from the newest */
	public array $messages = [];

	/** @var list<string>  "METHOD resource" of each received request, the batched ones included */
	public array $log = [];

	/** @var list<array<string, mixed>>  decoded bodies of the requests that have one */
	public array $bodies = [];

	/** @var array<string, Closure(int): ?Response>  overrides responses of a resource, gets the number of the call */
	public array $overrides = [];


	/** @param list<array{string, string}> $headers */
	public function addMessage(string $id, array $headers, int $date = 1_700_000_000, array $labelIds = ['INBOX']): void
	{
		$this->messages[$id] = ['date' => $date, 'labelIds' => $labelIds, 'headers' => $headers];
	}


	public function createManager(?Unsubscriber $unsubscriber = null): Manager
	{
		$client = new Google\Client;
		$client->setHttpClient(new HttpClient([
			'http_errors' => false,
			'handler' => fn(RequestInterface $request): PromiseInterface => Create::promiseFor($this->handle($request)),
		]));
		return new Manager(new Gmail($client), unsubscriber: $unsubscriber ?? new Unsubscriber(new HttpClient([
			'handler' => fn() => throw new LogicException('Unexpected request to a third party.'),
		])));
	}


	public static function error(int $code, string $reason, string $message): Response
	{
		return self::json(
			['error' => ['code' => $code, 'message' => $message, 'errors' => [['reason' => $reason, 'message' => $message]]]],
			$code,
		);
	}


	private function handle(RequestInterface $request): Response
	{
		if (str_starts_with($request->getUri()->getPath(), '/batch')) {
			return $this->handleBatch((string) $request->getBody());
		}

		$resource = substr($request->getUri()->getPath(), strlen('/gmail/v1/users/me/'));
		$this->log[] = $request->getMethod() . ' ' . $resource;
		if (($body = (string) $request->getBody()) !== '') {
			$this->bodies[] = json_decode($body, associative: true);
		}

		$calls = count(array_keys($this->log, end($this->log), true));
		$override = $this->overrides[end($this->log)] ?? null;
		if ($response = $override ? $override($calls) : null) {
			return $response;
		} elseif ($resource === 'messages') {
			parse_str($request->getUri()->getQuery(), $query);
			$offset = (int) ($query['pageToken'] ?? 0);
			$next = $offset + (int) $query['maxResults'];
			return self::json([
				'messages' => array_map(
					fn($id) => ['id' => (string) $id],
					array_slice(array_keys($this->messages), $offset, $next - $offset),
				),
			] + ($next < count($this->messages) ? ['nextPageToken' => (string) $next] : []));
		} elseif (preg_match('~^messages/(\w+)$~', $resource, $m) && isset($this->messages[$m[1]])) {
			return self::json($this->exportMessage($m[1], $request->getUri()->getQuery()));
		}
		return $resource === 'messages/batchModify'
			? new Response(204)
			: self::error(404, 'notFound', 'Requested entity was not found.');
	}


	private function handleBatch(string $body): Response
	{
		$parts = '';
		preg_match_all('~^Content-ID: (\S+)\s+GET (\S+) ~m', $body, $matches, PREG_SET_ORDER);
		foreach ($matches as [, $id, $uri]) {
			$response = Message::toString($this->handle(new Request('GET', $uri)));
			$parts .= "--X\r\nContent-Type: application/http\r\nContent-ID: response-$id\r\n\r\n$response\r\n";
		}
		return new Response(200, ['Content-Type' => 'multipart/mixed; boundary=X'], $parts . '--X--');
	}


	/** @return array<string, mixed> */
	private function exportMessage(string $id, string $query): array
	{
		preg_match_all('~metadataHeaders=([^&]+)~', $query, $m);
		$message = $this->messages[$id];
		$headers = array_filter($message['headers'], fn($header) => in_array($header[0], $m[1], true));
		return [
			'id' => $id,
			'internalDate' => (string) ($message['date'] * 1000),
			'labelIds' => $message['labelIds'],
			'payload' => ['headers' => array_map(fn($header) => ['name' => $header[0], 'value' => $header[1]], array_values($headers))],
		];
	}


	/** @param array<string, mixed> $data */
	private static function json(array $data, int $code = 200): Response
	{
		return new Response($code, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
	}
}
