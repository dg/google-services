<?php declare(strict_types=1);

use DG\Google\AuthException;
use DG\Google\Gmail\McpTools;
use Google\Service\Exception as GoogleException;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


test('filters are listed with the criteria they have', function () {
	$server = new GmailServer;
	$server->overrides['GET settings/filters'] = fn() => new Response(200, [], json_encode(['filter' => [
		[
			'id' => 'f1',
			'criteria' => ['from' => 'shop@example.com', 'hasAttachment' => true],
			'action' => ['addLabelIds' => ['L1'], 'removeLabelIds' => ['INBOX']],
		],
		['id' => 'f2', 'criteria' => ['query' => 'list:x'], 'action' => ['forward' => 'other@example.com']],
	]]));
	Assert::same([
		'untrustedContent' => true,
		'filters' => [
			[
				'filterId' => 'f1',
				'criteria' => ['from' => 'shop@example.com', 'hasAttachment' => true],
				'addLabelIds' => ['L1'],
				'removeLabelIds' => ['INBOX'],
				'forward' => null,
			],
			[
				'filterId' => 'f2',
				'criteria' => ['query' => 'list:x'],
				'addLabelIds' => [],
				'removeLabelIds' => [],
				'forward' => 'other@example.com',
			],
		],
	], (new McpTools(fn() => $server->createManager()))->listFilters());
});


test('a mailbox without filters', function () {
	$server = new GmailServer;
	$server->overrides['GET settings/filters'] = fn() => new Response(200, [], '{}');
	Assert::same([], $server->createManager()->listFilters());
});


test('a filter is created with the given criteria only', function () {
	$server = new GmailServer;
	$server->overrides['POST settings/filters'] = fn() => new Response(200, [], '{"id": "f1"}');
	$tools = new McpTools(fn() => $server->createManager());

	Assert::same(
		['filterId' => 'f1'],
		$tools->createFilter(from: 'shop@example.com', negatedQuery: 'invoice', addLabelIds: ['L1'], removeLabelIds: ['INBOX']),
	);
	Assert::same(['filterId' => 'f1'], $tools->createFilter(subject: 'Parcel', addLabelIds: ['L1']));
	Assert::same([
		[
			'criteria' => ['from' => 'shop@example.com', 'negatedQuery' => 'invoice'],
			'action' => ['addLabelIds' => ['L1'], 'removeLabelIds' => ['INBOX']],
		],
		['criteria' => ['subject' => 'Parcel'], 'action' => ['addLabelIds' => ['L1']]],
	], $server->bodies);
});


test('a filter without criteria or without actions is refused before any request', function () {
	$server = new GmailServer;
	$manager = $server->createManager();
	$message = 'A filter needs from, to, subject or query; negatedQuery alone would match nearly all mail.';
	Assert::exception(fn() => $manager->createFilter([], ['L1']), InvalidArgumentException::class, $message);
	Assert::exception(fn() => $manager->createFilter(['from' => ' '], ['L1']), InvalidArgumentException::class, $message);
	Assert::exception(fn() => $manager->createFilter(['negatedQuery' => 'a'], ['L1']), InvalidArgumentException::class, $message);
	Assert::exception(
		fn() => $manager->createFilter(['from' => 'a']),
		InvalidArgumentException::class,
		'A filter needs a label to add or remove.',
	);
	Assert::same([], $server->log);
});


test('a filter is deleted, an unknown one is an error', function () {
	$server = new GmailServer;
	$server->overrides['DELETE settings/filters/f1'] = fn() => new Response(204);
	$tools = new McpTools(fn() => $server->createManager());
	Assert::same(['deleted' => 'f1'], $tools->deleteFilter('f1'));
	Assert::exception(fn() => $tools->deleteFilter('f2'), GoogleException::class, '%a%Requested entity was not found.%a%', 404);
});


test('a token without the scope of filters is explained', function () {
	$server = new GmailServer;
	$manager = $server->createManager();
	$message = 'Gmail filters need the scope https://www.googleapis.com/auth/gmail.settings.basic, which the stored token does not have; re-run `php demo/authenticate.php` to grant it.';
	$calls = [
		'GET settings/filters' => fn() => $manager->listFilters(),
		'POST settings/filters' => fn() => $manager->createFilter(['from' => 'a'], ['L1']),
		'DELETE settings/filters/f1' => fn() => $manager->deleteFilter('f1'),
	];
	foreach ($calls as $request => $call) {
		$server->overrides[$request] = fn() => GmailServer::error(403, 'insufficientPermissions', 'Insufficient Permission');
		Assert::exception($call, AuthException::class, $message);
		$server->overrides[$request] = fn() => new Response(
			403,
			[],
			'{"error": {"details": [{"reason": "ACCESS_TOKEN_SCOPE_INSUFFICIENT"}]}}',
		);
		Assert::exception($call, AuthException::class, $message);
	}
});


test('another refusal is not blamed on the scope', function () {
	$server = new GmailServer;
	$server->overrides['GET settings/filters'] = fn() => GmailServer::error(403, 'domainPolicy', 'Disabled by the administrator.');
	Assert::exception(fn() => $server->createManager()->listFilters(), GoogleException::class, '%a%Disabled by the administrator.%a%', 403);
});


test('a label is created', function () {
	$server = new GmailServer;
	$server->overrides['POST labels'] = fn() => new Response(200, [], '{"id": "Label_1", "name": "Parcels"}');
	$tools = new McpTools(fn() => $server->createManager());
	Assert::same(['labelId' => 'Label_1'], $tools->createLabel(' Parcels '));
	Assert::same([['name' => 'Parcels']], $server->bodies);
	Assert::exception(fn() => $tools->createLabel(' '), InvalidArgumentException::class, 'Label name must not be empty.');
});
