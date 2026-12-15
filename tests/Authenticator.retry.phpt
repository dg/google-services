<?php declare(strict_types=1);

use DG\Google\Authenticator;
use Google\Service\{Exception as GoogleException, Gmail};
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fakeSleep.php';
require __DIR__ . '/GmailServer.php';


function createService(MockHandler $handler): Gmail
{
	$dir = __DIR__ . '/output/retry-' . getmypid();
	Nette\Utils\FileSystem::write("$dir/secret.json", '{"web": {"client_id": "id", "client_secret": "secret"}}');
	try {
		$client = (new ReflectionMethod(Authenticator::class, 'createClient'))->invoke(new Authenticator([], $dir));
	} finally {
		Nette\Utils\FileSystem::delete($dir);
	}
	$client->setHttpClient(new HttpClient(['handler' => $handler, 'http_errors' => false]));
	$GLOBALS['sleeps'] = [];
	return new Gmail($client);
}


test('a request over the rate limit is repeated until it succeeds', function () {
	$handler = new MockHandler([
		GmailServer::error(429, 'rateLimitExceeded', 'Quota exceeded'),
		GmailServer::error(403, 'userRateLimitExceeded', 'Quota exceeded'),
		new Response(429, [], 'Too Many Requests'),
		new Response(200, [], '{"emailAddress": "me@example.com"}'),
	]);
	Assert::same('me@example.com', createService($handler)->users->getProfile('me')->getEmailAddress());
	Assert::count(3, $GLOBALS['sleeps']);
});


test('the waiting outlasts a minute and ends with the message of Google', function () {
	$handler = new MockHandler(array_fill(0, 20, GmailServer::error(429, 'rateLimitExceeded', 'Quota exceeded')));
	$service = createService($handler);
	Assert::exception(fn() => $service->users->getProfile('me'), GoogleException::class, '%a%Quota exceeded%a%', 429);
	Assert::same(12, $handler->count());
	$total = array_sum($GLOBALS['sleeps']) / 1e6;
	Assert::true($total > 80 && $total < 110, "waited $total s");
});


test('a failure that may have been carried out is not repeated', function () {
	$handler = new MockHandler([
		GmailServer::error(503, 'backendError', 'Backend Error'),
		GmailServer::error(500, 'backendError', 'Backend Error'),
		GmailServer::error(403, 'insufficientPermissions', 'Insufficient Permission'),
	]);
	$service = createService($handler);
	foreach ([503, 500, 403] as $code) {
		Assert::exception(fn() => $service->users->getProfile('me'), GoogleException::class, null, $code);
	}
	Assert::same([], $GLOBALS['sleeps']);
});
