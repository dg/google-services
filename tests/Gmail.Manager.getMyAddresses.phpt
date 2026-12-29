<?php declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/GmailServer.php';


test('the main address and verified aliases in lowercase, fetched once', function () {
	$server = new GmailServer;
	$server->overrides['GET settings/sendAs'] = fn() => new Response(200, ['Content-Type' => 'application/json'], json_encode(['sendAs' => [
		['sendAsEmail' => 'Me@Example.com', 'isPrimary' => true],
		['sendAsEmail' => 'alias@example.com', 'verificationStatus' => 'accepted'],
		['sendAsEmail' => 'foreign@example.com', 'verificationStatus' => 'pending'],
	]]));
	$manager = $server->createManager();
	Assert::same(['me@example.com', 'alias@example.com'], $manager->getMyAddresses());
	Assert::same(['me@example.com', 'alias@example.com'], $manager->getMyAddresses());
	Assert::same(['GET settings/sendAs'], $server->log);
});
