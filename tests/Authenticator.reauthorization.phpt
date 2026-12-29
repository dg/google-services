<?php declare(strict_types=1);

use DG\Google\{Authenticator, AuthException, Calendar, Gmail, Slides};
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Mcp\Server\Exception\ToolCallException;
use Nette\Utils\{FileSystem, Json};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$dir = __DIR__ . '/output/reauthorization-' . getmypid();
FileSystem::write("$dir/secret.json", '{"web": {"client_id": "id", "client_secret": "secret"}}');
register_shutdown_function(fn() => FileSystem::delete($dir));


function createToken(string $name, int $created): array
{
	return [
		'access_token' => "access-$name",
		'refresh_token' => "refresh-$name",
		'scope' => "scope-$name",
		'expires_in' => 3600,
		'created' => $created,
	];
}


/** Authenticates, lets the token expire in memory and makes a request, for which the library refreshes it. */
function refreshInRequest(string $dir, array $stored): Google\Client
{
	FileSystem::write("$dir/token.json", Json::encode(createToken('old', time())));
	$client = (new Authenticator([], $dir))->authenticate();
	$client->setAccessToken(createToken('old', 0));
	FileSystem::write("$dir/token.json", Json::encode($stored));
	$client->setHttpClient(new HttpClient([
		'handler' => HandlerStack::create(new MockHandler([
			new Response(200, ['Content-Type' => 'application/json'], '{"access_token": "access-refreshed", "expires_in": 3600}'),
			new Response(200, ['Content-Type' => 'application/json'], '{"emailAddress": "me@example.com"}'),
		])),
	]));
	Assert::same('me@example.com', (new Google\Service\Gmail($client))->users->getProfile('me')->getEmailAddress());
	return $client;
}


test('a token refreshed by the library is stored with its refresh token and scope', function () use ($dir) {
	$client = refreshInRequest($dir, createToken('old', 0));
	$stored = Json::decode(FileSystem::read("$dir/token.json"), forceArrays: true);
	Assert::same($client->getAccessToken(), $stored);
	Assert::same(
		['access-refreshed', 'refresh-old', 'scope-old'],
		[$stored['access_token'], $stored['refresh_token'], $stored['scope']],
	);
});


test('a token refreshed by the library does not replace a new authorization', function () use ($dir) {
	$new = createToken('new', time());
	$client = refreshInRequest($dir, $new);
	Assert::same('access-refreshed', $client->getAccessToken()['access_token']);
	Assert::same($new, Json::decode(FileSystem::read("$dir/token.json"), forceArrays: true));
});


test('a running process takes over a new authorization', function () use ($dir) {
	$authenticator = new Authenticator([], $dir);
	FileSystem::write("$dir/token.json", Json::encode(createToken('old', time())));
	Assert::same('access-old', $authenticator->authenticate()->getAccessToken()['access_token']);

	FileSystem::write("$dir/token.json", Json::encode(createToken('new', time())));
	Assert::same('access-new', $authenticator->authenticate()->getAccessToken()['access_token']);
});


test('each tool call authenticates anew, so an authorization revoked between them is noticed', function () {
	$client = new Google\Client;
	$client->setHttpClient(new HttpClient([
		'handler' => fn() => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{}')),
	]));
	$cases = [
		[Calendar\McpTools::class, new Calendar\Manager($client), fn($tools) => $tools->listCalendars()],
		[Gmail\McpTools::class, new Gmail\Manager(new Google\Service\Gmail($client)), fn($tools) => $tools->listLabels()],
		[Slides\McpTools::class, new Slides\Manager($client), fn($tools) => $tools->getPresentation('p')],
	];
	foreach ($cases as [$class, $manager, $call]) {
		$revoked = false;
		$tools = new $class(function () use ($manager, &$revoked) {
			return $revoked ? throw new AuthException('Token revoked.') : $manager;
		});
		Assert::type('array', $call($tools));

		$revoked = true;
		Assert::exception(
			fn() => $call($tools),
			ToolCallException::class,
			'Google authentication failed: Token revoked. Re-authorize via `php demo/authenticate.php`.',
		);
	}
});
