<?php declare(strict_types=1);

use DG\Google\Gmail\{Manager, Recipient};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$split = (new ReflectionMethod(Manager::class, 'splitAddressList'))
	->getClosure();

/** @return array{string, ?string}[] */
$pairs = static fn(array $list): array => array_map(static fn(Recipient $r): array => [$r->email, $r->name], $list);


test('empty string returns empty array', function () use ($split, $pairs) {
	Assert::same([], $pairs($split('')));
});


test('bare email', function () use ($split, $pairs) {
	Assert::same([['a@b.cz', null]], $pairs($split('a@b.cz')));
});


test('display name with email', function () use ($split, $pairs) {
	Assert::same([['a@b.cz', 'Plain Name']], $pairs($split('Plain Name <a@b.cz>')));
});


test('quoted display name with email', function () use ($split, $pairs) {
	Assert::same([['a@b.cz', 'Doe']], $pairs($split('"Doe" <a@b.cz>')));
});


test('multiple bare emails', function () use ($split, $pairs) {
	Assert::same(
		[['a@b.cz', null], ['c@d.cz', null]],
		$pairs($split('a@b.cz, c@d.cz')),
	);
});


test('multiple addresses with display names', function () use ($split, $pairs) {
	Assert::same(
		[['a@b.cz', 'Plain'], ['c@d.cz', 'Other']],
		$pairs($split('Plain <a@b.cz>, Other <c@d.cz>')),
	);
});


test('quoted display name containing comma is kept as one address', function () use ($split, $pairs) {
	Assert::same(
		[['xKrausT@seznam.cz', 'Kraus, Tomáš']],
		$pairs($split('"Kraus, Tomáš" <xKrausT@seznam.cz>')),
	);
});


test('multiple addresses each with comma inside quoted display name', function () use ($split, $pairs) {
	Assert::same(
		[['a@b.cz', 'Doe, J.'], ['c@d.cz', 'Smith, B.']],
		$pairs($split('"Doe, J." <a@b.cz>, "Smith, B." <c@d.cz>')),
	);
});


test('escaped quotes inside quoted display name', function () use ($split, $pairs) {
	Assert::same(
		[['a@b.cz', 'Doe \"Joe\", Jr.'], ['c@d.cz', null]],
		$pairs($split('"Doe \"Joe\", Jr." <a@b.cz>, c@d.cz')),
	);
	Assert::same(
		[['a@b.cz', 'Doe \", J.'], ['c@d.cz', null], ['e@f.cz', null]],
		$pairs($split('"Doe \", J." <a@b.cz>, c@d.cz, e@f.cz')),
	);
});


test('unpaired quote belongs to the address before it', function () use ($split, $pairs) {
	Assert::same(
		[['c@d.cz', 'a@b.cz, "Doe'], ['e@f.cz', null]],
		$pairs($split('a@b.cz, "Doe <c@d.cz>, e@f.cz')),
	);
});


test('angle brackets inside display name', function () use ($split, $pairs) {
	Assert::same([['b@c.cz', 'x <a>']], $pairs($split('x <a> <b@c.cz>')));
	Assert::same([['b<c@d.cz', 'a']], $pairs($split('a<b<c@d.cz>')));
	Assert::same([['<a@b.cz> x', null]], $pairs($split('<a@b.cz> x')));
});


test('encoded display name cannot split the address or forge another one', function () use ($split, $pairs) {
	$encode = fn(string $name): string => '=?UTF-8?B?' . base64_encode($name) . '?=';
	Assert::same(
		[['jan@b.cz', 'Novák, Jan'], ['c@d.cz', null]],
		$pairs($split($encode('Novák, Jan') . ' <jan@b.cz>, c@d.cz')),
	);
	Assert::same([['jan@b.cz', 'Novák']], $pairs($split('"' . $encode('Novák') . '" <jan@b.cz>')));
	Assert::same(
		[['attacker@evil.cz', 'Boss <boss@b.cz>,']],
		$pairs($split($encode('Boss <boss@b.cz>,') . ' <attacker@evil.cz>')),
	);
});


test('mixed quoted and plain display names', function () use ($split, $pairs) {
	Assert::same(
		[['a@b.cz', 'Kraus, T.'], ['c@d.cz', 'Plain Name'], ['e@f.cz', null]],
		$pairs($split('"Kraus, T." <a@b.cz>, Plain Name <c@d.cz>, e@f.cz')),
	);
});
