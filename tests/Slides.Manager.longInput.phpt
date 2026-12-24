<?php declare(strict_types=1);

/**
 * Test: DG\Google\Slides\Manager and time linear to the length of input.
 */

use DG\Google\Slides\Manager;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


test('many occurrences of a substring', function () {
	$getRanges = (new ReflectionMethod(Manager::class, 'utf16Ranges'))->getClosure();
	$start = hrtime(true);
	$ranges = $getRanges(str_repeat('🎭 a ž ', 50_000), 'ž');
	Assert::true((hrtime(true) - $start) / 1e9 < 2);
	Assert::count(50_000, $ranges);
	Assert::same([5, 6], $ranges[0]);
	Assert::same([349_998, 349_999], end($ranges));
});
