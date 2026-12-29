<?php declare(strict_types=1);

use DG\Google\Gmail\Manager;
use Google\Service\Gmail\MessagePart;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$extract = fn(array $part): array => (new ReflectionMethod(Manager::class, 'extractBodies'))->invoke(null, new MessagePart($part));


function text(string $text, string $mimeType = 'text/plain', string $filename = ''): array
{
	return [
		'mimeType' => $mimeType,
		'filename' => $filename,
		'headers' => [],
		'body' => ['data' => rtrim(strtr(base64_encode($text), '+/', '-_'), '=')],
	];
}


function container(string $mimeType, array ...$parts): array
{
	return ['mimeType' => $mimeType, 'filename' => '', 'headers' => [], 'parts' => $parts];
}


test('alternatives', function () use ($extract) {
	Assert::same(['Text', null], $extract(text('Text')));
	Assert::same(['Text', '<b>Text</b>'], $extract(container('multipart/alternative', text('Text'), text('<b>Text</b>', 'text/html'))));
	Assert::same([null, null], $extract(container('multipart/mixed')));
});


test('a body split around an attachment is joined', function () use ($extract) {
	Assert::same(["Before\nAfter", null], $extract(container(
		'multipart/mixed',
		text('Before'),
		['mimeType' => 'application/pdf', 'filename' => 'a.pdf', 'headers' => [], 'body' => ['attachmentId' => 'A1']],
		text('After'),
	)));
	Assert::same(["Before\nAfter", "<p>Before</p>\n<p>After</p>"], $extract(container(
		'multipart/alternative',
		text("Before\nAfter"),
		container('multipart/mixed', text('<p>Before</p>', 'text/html'), text('<p>After</p>', 'text/html')),
	)));
});


test('attached files and messages do not belong to the body', function () use ($extract) {
	Assert::same(['Text', null], $extract(container(
		'multipart/mixed',
		text('Text'),
		text('Notes', filename: 'notes.txt'),
		container('message/rfc822', text('Original')),
	)));
});


test('a message without a text of its own shows the attached one', function () use ($extract) {
	Assert::same(['Original', null], $extract(container('multipart/mixed', container('message/rfc822', text('Original')))));
});
