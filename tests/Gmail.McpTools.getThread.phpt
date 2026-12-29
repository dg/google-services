<?php declare(strict_types=1);

use DG\Google\Gmail\{Manager, McpTools, Message, Recipient, Thread};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function createMessage(string $id, ?string $plaintext, ?string $html = null): Message
{
	return new Message(
		id: $id,
		date: new DateTimeImmutable('2027-01-01T00:00:00Z'),
		sender: new Recipient('a@example.com'),
		toRecipients: [],
		ccRecipients: [],
		replyToRecipients: [],
		subject: '',
		snippet: '',
		plaintextBody: $plaintext,
		htmlBody: $html,
		messageIdHeader: null,
		referencesHeader: null,
	);
}


function getThread(array $messages, mixed ...$args): array
{
	$manager = new class ($messages) extends Manager {
		public function __construct(
			private array $stubMessages,
		) {
		}


		public function fetchThread(string $threadId, string $format = 'full'): Thread
		{
			return new Thread($threadId, $this->stubMessages);
		}
	};
	return (new McpTools(fn() => $manager))->getThread('t1', ...$args);
}


test('the last messages are returned from the oldest one', function () {
	$messages = [createMessage('m1', 'a'), createMessage('m2', 'b'), createMessage('m3', 'c')];
	$result = getThread($messages, maxMessages: 2);
	Assert::same(['m2', 'm3'], array_column($result['messages'], 'id'));
	Assert::same([3, true], [$result['totalMessageCount'], $result['truncated']]);

	$result = getThread($messages, maxMessages: 3);
	Assert::same(['m1', 'm2', 'm3'], array_column($result['messages'], 'id'));
	Assert::same([3, false], [$result['totalMessageCount'], $result['truncated']]);
});


test('a long body is cut and marked', function () {
	$get = function (Message $message, mixed ...$args): array {
		$message = getThread([$message], ...$args)['messages'][0];
		return [$message['plaintextBody'], $message['htmlBody'], $message['bodyTruncated']];
	};
	Assert::same(['žluťoučký', null, false], $get(createMessage('m1', 'žluťoučký'), maxBodyLength: 9));
	Assert::same(['žluťoučk', null, true], $get(createMessage('m1', 'žluťoučký'), maxBodyLength: 8));
	Assert::same(['Hi', null, false], $get(createMessage('m1', null, '<p>Hi</p>'), maxBodyLength: 5));
	Assert::same(['Hi', '<p>Hi', true], $get(createMessage('m1', null, '<p>Hi</p>'), includeHtml: true, maxBodyLength: 5));
	Assert::same([null, null, false], $get(createMessage('m1', null)));
});
