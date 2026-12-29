<?php declare(strict_types=1);

use DG\Google\Gmail\{Manager, Recipient};
use Google\Service\Gmail\{Message, MessagePart, MessagePartBody, MessagePartHeader};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$parse = new ReflectionMethod(Manager::class, 'parseMessage');
$manager = (new ReflectionClass(Manager::class))->newInstanceWithoutConstructor();


test('a message without labels (a scheduled one) has an empty label list', function () use ($parse, $manager) {
	$payload = new MessagePart([
		'mimeType' => 'text/plain',
		'headers' => [new MessagePartHeader(['name' => 'Subject', 'value' => 'Hello'])],
		'body' => new MessagePartBody(['data' => rtrim(strtr(base64_encode('Body'), '+/', '-_'), '=')]),
	]);
	$msg = new Message(['id' => 'm1', 'internalDate' => '1700000000000', 'snippet' => '', 'payload' => $payload]);

	$parsed = $parse->invoke($manager, $msg);
	Assert::same([], $parsed->labelIds);
	Assert::same('Hello', $parsed->subject);
});


test('encoded headers are decoded, names of the addresses after the list is split', function () use ($parse, $manager) {
	$encode = fn(string $s): string => '=?UTF-8?B?' . base64_encode($s) . '?=';
	$headers = [
		'From' => $encode('Boss <boss@b.cz>,') . ' <attacker@evil.cz>',
		'To' => $encode('Novák, Jan') . ' <jan@b.cz>, me@b.cz',
		'Cc' => $encode('Dvořák, Petr') . ' <petr@b.cz>',
		'Reply-To' => $encode('Černá, Eva') . ' <eva@b.cz>',
		'Subject' => $encode('Schůzka, úterý'),
	];
	$parsed = $parse->invoke($manager, new Message([
		'id' => 'm1',
		'internalDate' => '1700000000000',
		'snippet' => '',
		'payload' => new MessagePart([
			'mimeType' => 'text/plain',
			'headers' => array_map(
				fn($name, $value) => new MessagePartHeader(['name' => $name, 'value' => $value]),
				array_keys($headers),
				$headers,
			),
		]),
	]));

	Assert::equal(new Recipient('attacker@evil.cz', 'Boss <boss@b.cz>,'), $parsed->sender);
	Assert::equal([new Recipient('jan@b.cz', 'Novák, Jan'), new Recipient('me@b.cz')], $parsed->toRecipients);
	Assert::equal([new Recipient('petr@b.cz', 'Dvořák, Petr')], $parsed->ccRecipients);
	Assert::equal([new Recipient('eva@b.cz', 'Černá, Eva')], $parsed->replyToRecipients);
	Assert::same('Schůzka, úterý', $parsed->subject);
});
