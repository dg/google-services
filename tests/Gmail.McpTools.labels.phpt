<?php declare(strict_types=1);

use DG\Google\Gmail\McpTools;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


function createServer(): GmailServer
{
	$server = new GmailServer;
	foreach (['threads/t1', 'messages/m1'] as $resource) {
		$server->overrides["POST $resource/modify"] = fn() => new Response(200, ['Content-Type' => 'application/json'], '{}');
	}
	return $server;
}


test('labels are added to and removed from a thread or a message', function () {
	$server = createServer();
	$tools = new McpTools($server->createManager(...));
	Assert::same(['threadId' => 't1', 'added' => ['A', 'B']], $tools->labelThread('t1', ['A', 'B']));
	Assert::same(['threadId' => 't1', 'removed' => ['A']], $tools->unlabelThread('t1', ['A']));
	Assert::same(['messageId' => 'm1', 'added' => ['A']], $tools->labelMessage('m1', ['A']));
	Assert::same(['messageId' => 'm1', 'removed' => ['A']], $tools->unlabelMessage('m1', ['A']));
	Assert::same(
		['POST threads/t1/modify', 'POST threads/t1/modify', 'POST messages/m1/modify', 'POST messages/m1/modify'],
		$server->log,
	);
	Assert::same(
		[['addLabelIds' => ['A', 'B']], ['removeLabelIds' => ['A']], ['addLabelIds' => ['A']], ['removeLabelIds' => ['A']]],
		$server->bodies,
	);
});


test('mail is not moved to Trash by a label, but it can be taken out of there', function () {
	$server = createServer();
	$tools = new McpTools($server->createManager(...));
	Assert::exception(
		fn() => $tools->labelThread('t1', ['A', 'TRASH']),
		InvalidArgumentException::class,
		'Use gmail_trash_thread to move mail to Trash.',
	);
	Assert::exception(
		fn() => $tools->labelMessage('m1', ['TRASH']),
		InvalidArgumentException::class,
		'Use gmail_trash_messages to move mail to Trash.',
	);
	Assert::same([], $server->log);
	$tools->unlabelMessage('m1', ['TRASH']);
	Assert::same([['removeLabelIds' => ['TRASH']]], $server->bodies);
});
