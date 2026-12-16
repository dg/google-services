<?php declare(strict_types=1);

use DG\Google\Gmail\{Exception, McpTools};
use Google\Service\Exception as GoogleException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


function createServer(int $count): GmailServer
{
	$server = new GmailServer;
	for ($i = 1; $i <= $count; $i++) {
		$server->addMessage("m$i", [['From', "Shop $i <shop$i@example.com>"], ['Subject', "Sale $i"]], 1_700_000_000 - $i);
	}
	return $server;
}


function countChanges(GmailServer $server): int
{
	return count(array_keys($server->log, 'POST messages/batchModify', true));
}


test('a preview counts all pages and shows the newest few', function () {
	$server = createServer(1203);
	$preview = $server->createManager()->previewMessages('from:shop');

	Assert::same(1203, $preview['count']);
	Assert::false($preview['limitReached']);
	Assert::same(['m1', 'm2', 'm3', 'm4', 'm5'], array_column($preview['sample'], 'messageId'));
	Assert::same('Sale 1', $preview['sample'][0]['subject']);
	Assert::same('shop1@example.com', $preview['sample'][0]['sender']->email);
	Assert::same(1_699_999_999, $preview['sample'][0]['date']->getTimestamp());
	Assert::same(0, countChanges($server));
});


test('all messages are listed before the first change and go by a thousand', function () {
	$server = createServer(2100);
	Assert::same(2100, $server->createManager()->modifyMessages('from:shop', 2100, ['L1'], ['INBOX']));

	Assert::same([
		...array_fill(0, 5, 'GET messages'),
		...array_fill(0, 3, 'POST messages/batchModify'),
	], $server->log);
	Assert::same([1000, 1000, 100], array_map(fn($body) => count($body['ids']), $server->bodies));
	Assert::same(array_keys($server->messages), array_merge(...array_column($server->bodies, 'ids')));
	Assert::same([['L1']], array_unique(array_column($server->bodies, 'addLabelIds'), SORT_REGULAR));
	Assert::same([['INBOX']], array_unique(array_column($server->bodies, 'removeLabelIds'), SORT_REGULAR));
});


test('trashing adds only the label TRASH', function () {
	$server = createServer(2);
	Assert::same(2, $server->createManager()->trashMessages('from:shop', 5));
	Assert::same([['addLabelIds' => ['TRASH'], 'ids' => ['m1', 'm2']]], $server->bodies);
});


test('more messages than expected change nothing', function () {
	$server = createServer(3);
	Assert::exception(
		fn() => $server->createManager()->trashMessages('from:shop', 2),
		Exception::class,
		'3 messages match, more than the expected 2, nothing was changed. Preview the query again.',
	);
	Assert::same(0, countChanges($server));
});


test('a query over the limit is reported by the preview and refused by the change', function () {
	$server = createServer(10_001);
	$manager = $server->createManager();
	$preview = $manager->previewMessages('from:shop');
	Assert::same(10_000, $preview['count']);
	Assert::true($preview['limitReached']);

	Assert::exception(
		fn() => $manager->trashMessages('from:shop', 20_000),
		Exception::class,
		'More than 10000 messages match, nothing was changed. Split the query, e.g. by before: and after:.',
	);
	Assert::same(0, countChanges($server));

	array_pop($server->messages);
	Assert::false($manager->previewMessages('from:shop')['limitReached']);
	Assert::same(10_000, $manager->trashMessages('from:shop', 10_000));
});


test('nothing matches', function () {
	$server = createServer(0);
	$manager = $server->createManager();
	Assert::same(['count' => 0, 'limitReached' => false, 'sample' => []], $manager->previewMessages('from:shop'));
	Assert::same(0, $manager->trashMessages('from:shop', 0));
	Assert::same(0, countChanges($server));
});


test('a failure in the middle says how many messages were changed', function () {
	$server = createServer(1500);
	$server->overrides['POST messages/batchModify'] = fn(int $call) => $call === 2
		? GmailServer::error(500, 'backendError', 'Backend Error')
		: null;
	$e = Assert::exception(
		fn() => $server->createManager()->trashMessages('from:shop', 1500),
		Exception::class,
		'At least 1000 of 1500 messages were changed, then the request failed: Backend Error',
	);
	Assert::type(GoogleException::class, $e->getPrevious());

	$server->log = [];
	$server->overrides['POST messages/batchModify'] = fn(int $call) => $call === 2
		? throw new ConnectException('Operation timed out', new Request('POST', '/'))
		: null;
	Assert::exception(
		fn() => $server->createManager()->trashMessages('from:shop', 1500),
		Exception::class,
		'At least 1000 of 1500 messages were changed, then the request failed: Operation timed out',
	);
});


test('a failure of the first change is thrown as it is', function () {
	$server = createServer(1);
	$server->overrides['POST messages/batchModify'] = fn() => GmailServer::error(400, 'invalidArgument', 'Invalid label: X');
	Assert::exception(
		fn() => $server->createManager()->modifyMessages('from:shop', 1, ['X']),
		GoogleException::class,
		'%a%Invalid label: X%a%',
		400,
	);
});


test('invalid input is refused before any request', function () {
	$server = createServer(1);
	$manager = $server->createManager();
	Assert::exception(fn() => $manager->previewMessages(' '), InvalidArgumentException::class, 'query must not be empty.');
	Assert::exception(fn() => $manager->trashMessages('', 1), InvalidArgumentException::class, 'query must not be empty.');
	Assert::exception(fn() => $manager->modifyMessages('a', 1), InvalidArgumentException::class, 'No label to add or remove.');

	$tools = new McpTools(fn() => $manager);
	Assert::exception(
		fn() => $tools->modifyMessages('a'),
		InvalidArgumentException::class,
		'addLabelIds or removeLabelIds must not be empty.',
	);
	Assert::exception(
		fn() => $tools->modifyMessages('a', ['TRASH'], dryRun: false, expectedCount: 1),
		InvalidArgumentException::class,
		'Use gmail_trash_messages to move messages to Trash.',
	);
	foreach ([fn() => $tools->trashMessages('a', dryRun: false), fn() => $tools->modifyMessages('a', ['L1'], dryRun: false)] as $call) {
		Assert::exception($call, InvalidArgumentException::class, 'A real run needs expectedCount, the count returned by the dry run.');
	}
	Assert::same([], $server->log);
});


test('the tools only preview unless told otherwise', function () {
	$server = createServer(1);
	$tools = new McpTools(fn() => $server->createManager());
	$preview = [
		'untrustedContent' => true,
		'dryRun' => true,
		'count' => 1,
		'limitReached' => false,
		'sample' => [[
			'messageId' => 'm1',
			'date' => (new DateTimeImmutable)->setTimestamp(1_699_999_999)->format(DATE_ATOM),
			'sender' => ['email' => 'shop1@example.com', 'name' => 'Shop 1'],
			'subject' => 'Sale 1',
		]],
	];
	Assert::same($preview, $tools->trashMessages('from:shop'));
	Assert::same($preview, $tools->modifyMessages('from:shop', removeLabelIds: ['INBOX'], expectedCount: 1));
	Assert::same(0, countChanges($server));

	Assert::same(['dryRun' => false, 'count' => 1], $tools->modifyMessages('from:shop', [], ['INBOX'], dryRun: false, expectedCount: 1));
	Assert::same(['dryRun' => false, 'count' => 1], $tools->trashMessages('from:shop', dryRun: false, expectedCount: 1));
	Assert::same([
		['ids' => ['m1'], 'removeLabelIds' => ['INBOX']],
		['addLabelIds' => ['TRASH'], 'ids' => ['m1']],
	], $server->bodies);
});
