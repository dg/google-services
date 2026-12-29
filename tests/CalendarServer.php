<?php declare(strict_types=1);

use DG\Google\Calendar\{Manager, McpTools};
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Promise\{Create, PromiseInterface};
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;


/**
 * Stands in for the Calendar API behind a real Google\Client, so that tests never touch the network.
 */
class CalendarServer
{
	/** @var list<array{string, string, string, mixed}>  method, resource, query and decoded body of each request */
	public array $log = [];


	public function __construct(
		/** @var array<string, array<string, mixed>|Closure(string): array<string, mixed>> keyed by "METHOD resource" */
		private readonly array $responses,
	) {
	}


	public function createManager(): Manager
	{
		$client = new Google\Client;
		$client->setHttpClient(new HttpClient([
			'http_errors' => false,
			'handler' => fn(RequestInterface $request): PromiseInterface => Create::promiseFor($this->handle($request)),
		]));
		return new Manager($client);
	}


	public function createTools(): McpTools
	{
		return new McpTools($this->createManager(...));
	}


	private function handle(RequestInterface $request): Response
	{
		$resource = substr($request->getUri()->getPath(), strlen('/calendar/v3/'));
		$query = $request->getUri()->getQuery();
		$body = (string) $request->getBody();
		$this->log[] = [$request->getMethod(), $resource, $query, $body === '' ? null : json_decode($body, associative: true)];
		$response = $this->responses[$request->getMethod() . ' ' . $resource]
			?? throw new LogicException("Unexpected request {$request->getMethod()} $resource");
		$data = $response instanceof Closure ? $response($query) : $response;
		return new Response(200, ['Content-Type' => 'application/json'], json_encode((object) $data, JSON_THROW_ON_ERROR));
	}
}
