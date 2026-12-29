<?php declare(strict_types=1);

use DG\Google\Slides\{Manager, McpTools};
use GuzzleHttp\{Client as HttpClient, HandlerStack};
use GuzzleHttp\Promise\{Create, PromiseInterface};
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;


/**
 * Stands in for the Slides API behind a real Google\Client, so that tests never touch the network.
 * It serves one presentation "p" at revision "rev1" and each change of it creates another revision.
 */
class SlidesServer
{
	/** @var list<array<string, mixed>>  decoded bodies of the changes */
	public array $updates = [];

	/** @var array<string, Closure(RequestInterface): Response>  responses of other resources, keyed by the path */
	public array $overrides = [];


	public function __construct(
		/** @var list<array<string, mixed>> page elements of the only slide "s1" */
		private readonly array $elements,
		/** @var list<array<string, mixed>> replies to each change */
		private readonly array $replies = [[]],
	) {
	}


	/** @return array<string, mixed>  an element with the text, to which the API adds a newline */
	public static function createShape(string $objectId, string $text): array
	{
		return ['objectId' => $objectId, 'shape' => ['text' => ['textElements' => [['textRun' => ['content' => "$text\n"]]]]]];
	}


	/** @return array<string, mixed>  a table with a single cell */
	public static function createTable(string $objectId, string $text): array
	{
		$cell = ['text' => ['textElements' => [['textRun' => ['content' => "$text\n"]]]]];
		return ['objectId' => $objectId, 'table' => ['rows' => 1, 'tableRows' => [['tableCells' => [$cell]]]]];
	}


	public function createTools(): McpTools
	{
		$client = new Google\Client;
		$client->setAccessToken(['access_token' => 'token', 'expires_in' => 3600, 'created' => time()]);
		$client->setHttpClient(new HttpClient([
			'http_errors' => false,
			'handler' => HandlerStack::create(
				fn(RequestInterface $request): PromiseInterface => Create::promiseFor($this->handle($request)),
			),
		]));
		return new McpTools(fn() => new Manager($client));
	}


	private function handle(RequestInterface $request): Response
	{
		$path = $request->getUri()->getPath();
		if (isset($this->overrides[$path])) {
			return $this->overrides[$path]($request);
		} elseif ($path === '/v1/presentations/p') {
			return self::json([
				'presentationId' => 'p',
				'revisionId' => 'rev' . (count($this->updates) + 1),
				'slides' => [['objectId' => 's1', 'pageElements' => $this->elements]],
			]);
		} elseif ($path === '/v1/presentations/p:batchUpdate') {
			$this->updates[] = json_decode((string) $request->getBody(), associative: true);
			return self::json([
				'presentationId' => 'p',
				'replies' => $this->replies,
				'writeControl' => ['requiredRevisionId' => 'rev' . (count($this->updates) + 1)],
			]);
		}
		throw new LogicException("Unexpected request {$request->getMethod()} $path");
	}


	/** @param array<string, mixed> $data */
	public static function json(array $data): Response
	{
		return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
	}
}
