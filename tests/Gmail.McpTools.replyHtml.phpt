<?php declare(strict_types=1);

use DG\Google\Gmail\McpTools;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


/** Runs the tool in a mailbox with one thread and returns the source of the mail it creates. */
function getMail(Closure $call): string
{
	$json = fn(array $data) => fn() => new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
	$message = [
		'id' => 'm1',
		'internalDate' => '1700000000000',
		'snippet' => '',
		'payload' => ['headers' => [
			['name' => 'From', 'value' => 'them@example.com'],
			['name' => 'Subject', 'value' => 'Hi'],
			['name' => 'Message-ID', 'value' => '<m1@example.com>'],
		]],
	];
	$server = new GmailServer;
	$server->overrides = [
		'GET settings/sendAs' => $json(['sendAs' => [['sendAsEmail' => 'me@example.com']]]),
		'GET threads/t1' => $json(['id' => 't1', 'messages' => [$message]]),
		'GET drafts/d1' => $json(['id' => 'd1', 'message' => ['payload' => ['headers' => []]]]),
		'POST drafts' => $json(['id' => 'd1']),
		'PUT drafts/d1' => $json(['id' => 'd1']),
		'POST messages/send' => $json(['id' => 'm2']),
	];
	$call(new McpTools($server->createManager(...)));
	Assert::count(1, $server->bodies);
	$raw = $server->bodies[0]['raw'] ?? $server->bodies[0]['message']['raw'];
	return base64_decode(strtr($raw, '-_', '+/'), strict: true);
}


$tools = [
	fn(McpTools $tools, ...$args) => $tools->createDraftReply('t1', ...$args),
	fn(McpTools $tools, ...$args) => $tools->updateDraftReply('d1', 't1', ...$args),
	fn(McpTools $tools, ...$args) => $tools->sendReply('t1', ...$args),
];


test('a reply is plain text by default', function () use ($tools) {
	foreach ($tools as $tool) {
		$mail = getMail(fn(McpTools $tools) => $tool($tools, body: 'Hello'));
		Assert::contains('In-Reply-To: <m1@example.com>', $mail);
		Assert::contains('Content-Type: text/plain; charset=UTF-8', $mail);
		Assert::notContains('text/html', $mail);
	}
});


test('an HTML reply has a plaintext alternative', function () use ($tools) {
	foreach ($tools as $tool) {
		$mail = getMail(fn(McpTools $tools) => $tool($tools, body: 'Own text', htmlBody: '<b>Hello</b>'));
		Assert::match(
			'%A%Content-Type: multipart/alternative;%A%Content-Type: text/plain; charset=UTF-8%A%Own text%A%Content-Type: text/html; charset=UTF-8%A%<b>Hello</b>%A%',
			$mail,
		);

		$mail = getMail(fn(McpTools $tools) => $tool($tools, body: '', htmlBody: '<b>Hello</b>'));
		Assert::match(
			"%A%Content-Type: text/plain; charset=UTF-8%A%\n\nHello\n%A%Content-Type: text/html; charset=UTF-8%A%<b>Hello</b>%A%",
			$mail,
		);
	}
});
