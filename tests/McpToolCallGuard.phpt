<?php declare(strict_types=1);

use DG\Google\{AuthException, Gmail, McpToolCallGuard, Slides};
use Google\Service\Exception as GoogleException;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry\{ElementReference, ReferenceHandlerInterface, ToolReference};
use Mcp\Server\Exception\ToolCallException;
use Nette\Utils\AssertionException;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/** Calls a tool with parameters threadId and body through the guard. */
function callTool(Closure $tool, array $arguments = []): mixed
{
	$handler = new class ($tool) implements ReferenceHandlerInterface {
		public function __construct(
			private Closure $tool,
		) {
		}


		public function handle(ElementReference $reference, array $arguments): mixed
		{
			return ($this->tool)();
		}
	};
	$schema = ['type' => 'object', 'properties' => ['threadId' => ['type' => 'string'], 'body' => ['type' => 'string']]];
	$tool = new Tool(name: 'test_tool', title: null, inputSchema: $schema, description: null, annotations: null);
	return (new McpToolCallGuard($handler))->handle(new ToolReference($tool, fn() => null), $arguments);
}


test('unknown arguments are refused before the tool runs', function () {
	$called = false;
	$tool = function () use (&$called) {
		$called = true;
		return 'result';
	};
	Assert::same('result', callTool($tool, ['threadId' => 't1', 'body' => 'x', '_session' => null, '_request' => null]));

	$called = false;
	Assert::exception(
		fn() => callTool($tool, ['threadId' => 't1', 'cc' => [], 'html' => '', '_session' => null]),
		ToolCallException::class,
		'Unknown parameter cc, html, nothing was done. test_tool accepts threadId, body.',
	);
	Assert::false($called);
});


test('messages written for the caller are passed clean', function () {
	foreach ([
		new InvalidArgumentException('Problem.'),
		new AssertionException('Problem.'),
		new AuthException('Problem.'),
		new Gmail\Exception('Problem.'),
		new Slides\Exception('Problem.'),
	] as $exception) {
		$e = Assert::exception(fn() => callTool(fn() => throw $exception), ToolCallException::class, 'Problem.');
		Assert::same($exception, $e->getPrevious());
	}
	$exception = new ToolCallException('Problem.');
	Assert::same($exception, Assert::exception(fn() => callTool(fn() => throw $exception), ToolCallException::class));
});


test('an error of the API carries its message', function () {
	Assert::exception(
		fn() => callTool(fn() => throw new GoogleException('{"error": …}', 404, null, [['message' => 'Not found.']])),
		ToolCallException::class,
		'Google API error: Not found.',
	);
	Assert::exception(
		fn() => callTool(fn() => throw new GoogleException('Bad gateway', 502)),
		ToolCallException::class,
		'Google API error: Bad gateway',
	);
});


test('an unexpected error says where it comes from', function () {
	Assert::exception(
		fn() => callTool(fn() => throw new RuntimeException('Bug')),
		ToolCallException::class,
		'Bug (RuntimeException in McpToolCallGuard.phpt:%d%)',
	);
});
