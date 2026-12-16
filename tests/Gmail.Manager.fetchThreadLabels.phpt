<?php declare(strict_types=1);

use Google\Service\Exception as GoogleException;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


/** @param list<list<string>> $messages  labels of each message */
function respondWithThread(array $messages): Closure
{
	return fn() => new Response(200, ['Content-Type' => 'application/json'], json_encode([
		'messages' => array_map(fn($labels) => ['labelIds' => $labels], $messages),
	]));
}


test('labels are those of the latest message outside Trash and Spam', function () {
	$server = new GmailServer;
	$server->overrides = [
		'GET threads/t1' => respondWithThread([['SENT'], ['INBOX', 'UNREAD']]),
		'GET threads/t2' => respondWithThread([['INBOX'], ['TRASH', 'UNREAD']]),
		'GET threads/t3' => respondWithThread([['TRASH'], ['SPAM']]),
		'GET threads/t4' => respondWithThread([[]]),
	];

	Assert::same(
		['t1' => ['INBOX', 'UNREAD'], 't2' => ['INBOX'], 't3' => null, 't4' => [], 'gone' => null],
		$server->createManager()->fetchThreadLabels(['t1', 't2', 't3', 't4', 'gone']),
	);
	Assert::same([], $server->createManager()->fetchThreadLabels([]));
});


test('an error other than a missing thread is not taken for a deletion', function () {
	$server = new GmailServer;
	$server->overrides = ['GET threads/t1' => fn() => GmailServer::error(500, 'backendError', 'Backend Error')];

	Assert::exception(
		fn() => $server->createManager()->fetchThreadLabels(['t1']),
		GoogleException::class,
	);
});
