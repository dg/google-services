<?php declare(strict_types=1);

namespace DG\Google;

use Google\Service\Exception as GoogleException;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry\{ElementReference, ReferenceHandlerInterface, ToolReference};
use Mcp\Server\Exception\ToolCallException;
use Nette\Utils\AssertionException;
use function is_array, sprintf;


/**
 * Centralizes the error→ToolCallException conversion for every MCP tool in one place, so the
 * individual McpTools methods don't each have to wrap their body in a `safe()` closure. Decorates
 * the SDK's ReferenceHandler (set via Server\Builder::setReferenceHandler) and converts anything a
 * tool body throws — including failures from the SDK's own argument casting — into a
 * ToolCallException, which the SDK renders as a CallToolResult with isError=true so the model can
 * self-correct. Without this, an unexpected \Throwable escaping a tool becomes an opaque JSON-RPC
 * -32603 ("Error while executing tool") with no message.
 *
 * Conversion rules (first match wins):
 *   - ToolCallException: already shaped by the tool itself (auth via getManager, the send-gate, the
 *     attachment sandbox) — rethrown unchanged.
 *   - Google\Service\Exception: it becomes "Google API error: <upstream message>".
 *   - InvalidArgumentException / Nette AssertionException / exceptions of this library: their messages
 *     are written for the caller, so the clean message is forwarded without debug noise.
 *   - any other \Throwable (TypeError, "method on null", a bare RuntimeException): wrapped with
 *     message + class + file:line so genuine bugs surface with context.
 */
final readonly class McpToolCallGuard implements ReferenceHandlerInterface
{
	/** added to the arguments by the SDK */
	private const InternalArguments = ['_session', '_request'];


	public function __construct(
		private ReferenceHandlerInterface $handler,
	) {
	}


	/**
	 * @param array<string, mixed> $arguments
	 */
	public function handle(ElementReference $reference, array $arguments): mixed
	{
		if ($reference instanceof ToolReference) {
			self::checkArguments($reference->tool, $arguments);
		}

		// The typed catches are reachable (the handler runs tool code via reflection); PHPStan
		// flags them dead because the SDK interface under-declares @throws — scoped-ignored in phpstan.neon.
		try {
			return $this->handler->handle($reference, $arguments);
		} catch (ToolCallException $e) {
			// Already shaped by the tool (auth/getManager, send-gate, sandbox) — pass through.
			throw $e;
		} catch (GoogleException $e) {
			throw new ToolCallException('Google API error: ' . self::extractGoogleError($e), 0, $e);
		} catch (\InvalidArgumentException|AssertionException|AuthException|Gmail\Exception|Slides\Exception $e) {
			throw new ToolCallException($e->getMessage(), 0, $e);
		} catch (\Throwable $e) {
			throw new ToolCallException(
				sprintf('%s (%s in %s:%d)', $e->getMessage(), $e::class, basename($e->getFile()), $e->getLine()),
				0,
				$e,
			);
		}
	}


	/**
	 * Refuses arguments the tool does not have. The SDK ignores them, so e.g. a mistyped `cc` would be lost silently.
	 * @param array<string, mixed> $arguments
	 */
	private static function checkArguments(Tool $tool, array $arguments): void
	{
		$known = array_keys((array) ($tool->inputSchema['properties'] ?? []));
		$unknown = array_diff(array_keys($arguments), $known, self::InternalArguments);
		if ($unknown) {
			throw new ToolCallException(sprintf(
				'Unknown parameter %s, nothing was done. %s accepts %s.',
				implode(', ', $unknown),
				$tool->name,
				$known ? implode(', ', $known) : 'no parameters',
			));
		}
	}


	private static function extractGoogleError(GoogleException $e): string
	{
		$errors = $e->getErrors();
		if (is_array($errors) && $errors) {
			$first = $errors[0];
			if (isset($first['message'])) {
				return (string) $first['message'];
			}
		}
		return $e->getMessage();
	}
}
