<?php declare(strict_types=1);

/**
 * Test: DG\Google\Gmail\Manager and time linear to the length of input, even without JIT.
 * @phpIni pcre.jit=0
 */

use DG\Google\Gmail\{Manager, Recipient};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function assertFast(Closure $function): void
{
	$start = hrtime(true);
	$function();
	Assert::true((hrtime(true) - $start) / 1e9 < 2);
}


$split = (new ReflectionMethod(Manager::class, 'splitAddressList'))->getClosure();


test('many recipients', function () use ($split) {
	assertFast(function () use ($split) {
		$recipients = $split(str_repeat('"Doe, J." <a@b.cz>, ', 20_000));
		Assert::count(20_000, $recipients);
		Assert::equal(new Recipient('a@b.cz', 'Doe, J.'), end($recipients));
	});
});


test('many different recipients', function () {
	$extract = (new ReflectionMethod(Manager::class, 'extractEmails'))->getClosure();
	$emails = array_map(fn(int $i): string => "a@b.c$i", range(1, 100_000));
	$recipients = array_map(fn(string $email): Recipient => new Recipient($email), $emails);
	assertFast(fn() => Assert::same($emails, $extract([new Recipient(''), ...$recipients, ...$recipients])));
});


test('many angle brackets', function () use ($split) {
	$header = str_repeat('<', 250_000) . '>a';
	assertFast(fn() => Assert::equal([new Recipient($header)], $split($header)));
});
