<?php declare(strict_types=1);

use DG\Google\Gmail\{Exception, McpTools, Unsubscriber};
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';

const OneClick = [
	['Authentication-Results', 'mx.google.com; dkim=pass header.i=@shop.com'],
	['List-Unsubscribe', '<https://u.shop.com/token>'],
	['List-Unsubscribe-Post', 'List-Unsubscribe=One-Click'],
];


test('messages are grouped by sender, the most frequent first', function () {
	$server = new GmailServer;
	$server->addMessage('a3', [['From', 'Paper <paper@example.com>']], 1_700_000_500);
	$server->addMessage('b3', [['From', '"Shop, receipts" <NEWS@shop.com>']], 1_700_000_400, ['INBOX', 'UNREAD']);
	$server->addMessage('b2', [['From', 'Shop <news@shop.com>'], ...OneClick], 1_700_000_300);
	$server->addMessage('b1', [['From', 'Shop <news@shop.com>'], ['List-Unsubscribe', '<mailto:u@shop.com>']], 1_700_000_200, ['UNREAD']);
	$server->addMessage('c1', [], 1_700_000_100);

	$date = fn(int $time) => (new DateTimeImmutable)->setTimestamp($time)->format(DATE_ATOM);
	Assert::same([
		'untrustedContent' => true,
		'scannedCount' => 5,
		'limitReached' => false,
		'senders' => [
			[
				'sender' => ['email' => 'NEWS@shop.com', 'name' => 'Shop, receipts'],
				'messageCount' => 3,
				'unreadCount' => 2,
				'lastDate' => $date(1_700_000_400),
				'messageId' => 'b2', // the latest one that can be unsubscribed from
				'unsubscribe' => 'oneClick',
				'host' => 'u.shop.com',
			],
			[
				'sender' => ['email' => 'paper@example.com', 'name' => 'Paper'],
				'messageCount' => 1,
				'unreadCount' => 0,
				'lastDate' => $date(1_700_000_500),
				'messageId' => 'a3',
				'unsubscribe' => 'none',
				'host' => null,
			],
			[
				'sender' => ['email' => '', 'name' => null],
				'messageCount' => 1,
				'unreadCount' => 0,
				'lastDate' => $date(1_700_000_100),
				'messageId' => 'c1',
				'unsubscribe' => 'none',
				'host' => null,
			],
		],
	], (new McpTools(fn() => $server->createManager()))->listSubscriptions('category:promotions'));
});


test('the scan stops at the limit and says so', function () {
	$server = new GmailServer;
	for ($i = 1; $i <= 13; $i++) {
		$server->addMessage("m$i", [['From', 'news@shop.com']]);
	}
	$manager = $server->createManager();
	$result = $manager->listSubscriptions('a', 12);
	Assert::same([12, true, 12], [$result['scannedCount'], $result['limitReached'], $result['senders'][0]['messageCount']]);
	Assert::same(12, count(preg_grep('~^GET messages/~', $server->log)));

	$result = $manager->listSubscriptions('a', 13);
	Assert::same([13, false], [$result['scannedCount'], $result['limitReached']]);
});


test('an empty result and an empty query', function () {
	$manager = (new GmailServer)->createManager();
	Assert::same(['scannedCount' => 0, 'limitReached' => false, 'senders' => []], $manager->listSubscriptions('a'));
	Assert::exception(fn() => $manager->listSubscriptions(' '), InvalidArgumentException::class, 'query must not be empty.');
});


test('a refused item of the scan is asked for again', function () {
	$server = new GmailServer;
	$server->addMessage('m1', [['From', 'news@shop.com']]);
	$server->addMessage('m2', [['From', 'news@shop.com']]);
	$server->overrides['GET messages/m2'] = fn(int $call) => $call === 1
		? GmailServer::error(429, 'rateLimitExceeded', 'Too many concurrent requests for user.')
		: null;
	require __DIR__ . '/fakeSleep.php';
	Assert::same(2, $server->createManager()->listSubscriptions('a')['scannedCount']);
	Assert::same([500_000], $GLOBALS['sleeps']);
});


test('unsubscribing posts to the URL of the message', function () {
	$server = new GmailServer;
	$server->addMessage('m1', [['From', 'Shop <news@shop.com>'], ...OneClick]);
	$server->addMessage('m2', [['From', 'Shop <news@shop.com>']]);
	$handler = new MockHandler([new Response]);
	$tools = new McpTools(fn() => $server->createManager(new Unsubscriber(new Client(['handler' => $handler]), fn() => ['93.184.215.14'])));

	Assert::same([
		'untrustedContent' => true,
		'sender' => ['email' => 'news@shop.com', 'name' => 'Shop'],
		'acceptedBy' => 'u.shop.com',
	], $tools->unsubscribe('m1'));
	Assert::same('https://u.shop.com/token', (string) $handler->getLastRequest()->getUri());

	Assert::exception(fn() => $tools->unsubscribe('m2'), Exception::class, 'The message offers no way to unsubscribe.');
});
