<?php declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


/** @param array<string, array{string, list<string>}> $messages  sender and labels by the ID of a message */
function search(array $messages): array
{
	$json = fn(array $data) => fn() => new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
	$server = new GmailServer;
	$server->overrides = [
		'GET settings/sendAs' => $json(['sendAs' => [['sendAsEmail' => 'me@example.com']]]),
		'GET threads' => $json(['threads' => [['id' => 't1']]]),
		'GET threads/t1' => $json(['id' => 't1', 'messages' => array_map(fn($id, $message) => [
			'id' => $id,
			'internalDate' => '1700000000000',
			'snippet' => "snippet&#39;s &lt;$id&gt; &amp;amp;",
			'labelIds' => $message[1],
			'payload' => ['headers' => [['name' => 'From', 'value' => $message[0]]]],
		], array_keys($messages), $messages)]),
	];
	[$thread] = $server->createManager()->searchThreads('x')['threads'];
	return [$thread['sender']->email, $thread['snippet'], $thread['messageCount']];
}


test('a thread is described by its last message', function () {
	Assert::same(['me@example.com', "snippet's <m2> &amp;", 2], search([
		'm1' => ['a@example.com', ['INBOX']],
		'm2' => ['me@example.com', ['SENT']],
	]));
});


test('an unsent draft is not the last message', function () {
	Assert::same(['a@example.com', "snippet's <m1> &amp;", 2], search([
		'm1' => ['a@example.com', ['INBOX']],
		'd1' => ['me@example.com', ['DRAFT']],
	]));
});


test('a thread with nothing but a draft is described by it', function () {
	Assert::same(['me@example.com', "snippet's <d1> &amp;", 1], search(['d1' => ['me@example.com', ['DRAFT']]]));
});
