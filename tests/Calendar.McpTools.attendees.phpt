<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


function createServer(string ...$attendees): CalendarServer
{
	$event = ['id' => 'e1', 'attendees' => array_map(fn(string $email) => ['email' => $email], $attendees)];
	return new CalendarServer([
		'GET calendars/primary/events/e1' => $event,
		'PUT calendars/primary/events/e1' => $event,
	]);
}


/** @return list<array{string, list<string>}>  who is notified and the attendees of each update */
function getUpdates(CalendarServer $server): array
{
	$updates = array_filter($server->log, fn($request) => $request[0] === 'PUT');
	return array_map(fn($request) => [$request[2], array_column($request[3]['attendees'] ?? [], 'email')], array_values($updates));
}


test('only the new attendees are reported and notified', function () {
	$server = createServer('a@example.com');
	Assert::same(
		['eventId' => 'e1', 'added' => ['b@example.com']],
		$server->createTools()->addAttendees('e1', ['A@example.com', 'b@example.com']),
	);
	Assert::same([
		['sendUpdates=none', []],
		['sendUpdates=all', ['b@example.com']],
		['sendUpdates=none', ['a@example.com', 'b@example.com']],
	], getUpdates($server));
});


test('the first attendees are reported too', function () {
	$server = createServer();
	Assert::same(['b@example.com'], $server->createTools()->addAttendees('e1', ['b@example.com'])['added']);
	Assert::same([['sendUpdates=all', ['b@example.com']]], getUpdates($server));
});


test('nobody is reported when all of them attend already', function () {
	$server = createServer('a@example.com');
	Assert::same([], $server->createTools()->addAttendees('e1', ['a@example.com'])['added']);
	Assert::same([], getUpdates($server));
});


test('only those who attended are reported as removed', function () {
	$server = createServer('a@example.com', 'b@example.com');
	Assert::same(
		['eventId' => 'e1', 'removed' => ['b@example.com']],
		$server->createTools()->removeAttendees('e1', ['B@example.com', 'nobody@example.com']),
	);
	Assert::same([['sendUpdates=none', ['a@example.com']]], getUpdates($server));

	$server = createServer('a@example.com');
	Assert::same([], $server->createTools()->removeAttendees('e1', ['nobody@example.com'])['removed']);
	Assert::same([], getUpdates($server));
});
