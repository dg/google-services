<?php declare(strict_types=1);

use DG\Google\Gmail\{Exception, Manager};
use Google\Service\Exception as GoogleException;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function collectBatch(array $ids, Closure $execute, array &$pauses = []): array
{
	$sleep = function (float $seconds) use (&$pauses): void {
		$pauses[] = $seconds;
	};
	return (new ReflectionMethod(Manager::class, 'collectBatch'))->invoke(null, $ids, $execute, $sleep);
}


function refusal(): GoogleException
{
	return new GoogleException('Too many concurrent requests for user.', 429, null, [['reason' => 'rateLimitExceeded']]);
}


test('IDs go in batches of ten and the responses keep their keys', function () {
	$sizes = [];
	$ids = array_map(fn($n) => "t$n", range(1, 25));
	$responses = collectBatch($ids, function (array $chunk) use (&$sizes) {
		$sizes[] = count($chunk);
		return array_combine($chunk, array_map(strtoupper(...), $chunk));
	});

	Assert::same([10, 10, 5], $sizes);
	Assert::same(array_combine($ids, array_map(strtoupper(...), $ids)), $responses);
});


test('only the refused IDs are requested again', function () {
	$calls = [];
	$responses = collectBatch(['a', 'b', 'c'], function (array $chunk) use (&$calls) {
		$calls[] = $chunk;
		return count($calls) === 1
			? ['a' => 'A', 'b' => refusal(), 'c' => 'C']
			: ['b' => 'B'];
	});

	Assert::same([['a', 'b', 'c'], ['b']], $calls);
	Assert::equal(['a' => 'A', 'c' => 'C', 'b' => 'B'], $responses);
});


test('a numeric ID stays a string when requested again', function () {
	$calls = [];
	$responses = collectBatch(['1553605960021155688'], function (array $chunk) use (&$calls) {
		$calls[] = $chunk;
		return ['1553605960021155688' => count($calls) === 1 ? refusal() : 'draft'];
	});

	Assert::same([['1553605960021155688'], ['1553605960021155688']], $calls);
	Assert::same(['1553605960021155688' => 'draft'], $responses);
});


test('an exhausted quota is waited out for more than a minute, then it ends with advice', function () {
	$calls = [];
	$pauses = [];
	$refuse = function (array $chunk) use (&$calls) {
		$calls[] = $chunk;
		return array_fill_keys($chunk, refusal());
	};
	Assert::exception(
		function () use ($refuse, &$pauses) {
			collectBatch(range('a', 'l'), $refuse, $pauses);
		},
		Exception::class,
		'Gmail keeps refusing requests as too many even after 95 seconds of waiting, 12 of them remain. Try again later or ask for fewer items.',
	);
	Assert::same([0.5, 1.0, 2.0, 4.0, 8.0, 16.0, 32.0, 32.0], $pauses);
	Assert::same(array_fill(0, 9, range('a', 'j')), $calls); // the rest is not sent in vain
});


test('progress returns the pauses to the beginning', function () {
	$pauses = [];
	$calls = 0;
	$ids = range('a', 'c');
	$responses = collectBatch($ids, function (array $chunk) use (&$calls) {
		return ++$calls % 3 === 0
			? [$chunk[0] => 'ok'] + array_fill_keys($chunk, refusal())
			: array_fill_keys($chunk, refusal());
	}, $pauses);

	Assert::same(array_fill_keys($ids, 'ok'), $responses);
	Assert::same([0.5, 1.0, 0.5, 1.0, 2.0, 0.5, 1.0, 2.0], $pauses);
});


test('another failure is thrown as it is', function () {
	$failure = new GoogleException('Requested entity was not found.', 404);
	Assert::exception(
		fn() => collectBatch(['a'], fn() => ['a' => $failure]),
		GoogleException::class,
		'Requested entity was not found.',
	);
});
