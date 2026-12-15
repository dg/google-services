<?php declare(strict_types=1);

use DG\Google\Gmail\{Exception, Manager};
use Google\Service\Exception as GoogleException;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function collectBatch(array $ids, Closure $execute): array
{
	return (new ReflectionMethod(Manager::class, 'collectBatch'))->invoke(null, $ids, $execute, 0);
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


test('an ID refused every time ends the search with advice', function () {
	$calls = 0;
	$refuse = function (array $chunk) use (&$calls) {
		$calls++;
		return array_fill_keys($chunk, refusal());
	};
	Assert::exception(
		fn() => collectBatch(['a', 'b'], $refuse),
		Exception::class,
		'Gmail keeps refusing 2 requests as too many at once; try a smaller page.',
	);
	Assert::same(4, $calls);
});


test('another failure is thrown as it is', function () {
	$failure = new GoogleException('Requested entity was not found.', 404);
	Assert::exception(
		fn() => collectBatch(['a'], fn() => ['a' => $failure]),
		GoogleException::class,
		'Requested entity was not found.',
	);
});
