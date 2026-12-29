<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/SlidesServer.php';


test('tools working with the text of a shape refuse a table', function () {
	$server = new SlidesServer([SlidesServer::createTable('t1', 'Price')]);
	$tools = $server->createTools();
	foreach ([
		fn() => $tools->getTextStyles('p', 't1'),
		fn() => $tools->setShapeText('p', 't1', 'New'),
		fn() => $tools->formatText('p', 't1', 'Price', bold: true),
	] as $call) {
		Assert::exception(
			$call,
			InvalidArgumentException::class,
			"Element 't1' is a table; text in its cells can be changed only by replacing it in the whole presentation.",
		);
	}
	Assert::same([], $server->updates);
});


test('an element that does not exist', function () {
	$tools = (new SlidesServer([]))->createTools();
	foreach ([
		fn() => $tools->getTextStyles('p', 'x'),
		fn() => $tools->setShapeText('p', 'x', 'New'),
		fn() => $tools->formatText('p', 'x', 'Price', bold: true),
	] as $call) {
		Assert::exception($call, InvalidArgumentException::class, "Element 'x' was not found or is not a text-bearing shape.");
	}
});


test('text styles are marked as untrusted content', function () {
	$tools = (new SlidesServer([SlidesServer::createShape('x', 'Hello')]))->createTools();
	Assert::same([
		'untrustedContent' => true,
		'objectId' => 'x',
		'runs' => [[
			'start' => 0,
			'end' => 0,
			'content' => "Hello\n",
			'bold' => false,
			'italic' => false,
			'underline' => false,
			'fontSizePt' => null,
			'color' => null,
		]],
	], $tools->getTextStyles('p', 'x'));
});
