<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/SlidesServer.php';


function insert(string $existing, string $text, mixed ...$args): array
{
	$server = new SlidesServer([SlidesServer::createShape('x', $existing)]);
	$server->createTools()->insertText('p', 'x', $text, ...$args);
	Assert::count(1, $server->updates);
	Assert::count(1, $server->updates[0]['requests']);
	$request = $server->updates[0]['requests'][0]['insertText'];
	return [$request['objectId'], $request['insertionIndex'], $request['text']];
}


test('text is appended before the newline the API keeps at the end', function () {
	Assert::same(['x', 5, ' world'], insert('Hello', ' world'));
	Assert::same(['x', 0, 'Hello'], insert('', 'Hello'));
	Assert::same(['x', 6, "\nworld"], insert("Hello\n", "\nworld"));
});


test('the end is counted in UTF-16 code units', function () {
	Assert::same(['x', 4, '!'], insert('Ča😀', '!'));
});


test('text is inserted at the given index', function () {
	Assert::same(['x', 0, 'Hello '], insert('world', 'Hello ', 0));
	Assert::same(['x', 2, 'x'], insert('world', 'x', 2));
});


test('an element that does not exist', function () {
	$server = new SlidesServer([]);
	Assert::exception(
		fn() => $server->createTools()->insertText('p', 'x', 'Hello'),
		InvalidArgumentException::class,
		"Element 'x' was not found or is not a text-bearing shape.",
	);
	Assert::same([], $server->updates);
});
