<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


/** Serves $count events by pages of two. */
function createServer(int $count): CalendarServer
{
	return new CalendarServer([
		'GET users/me/settings/timezone' => ['value' => 'Europe/Prague'],
		'GET calendars/primary/events' => function (string $query) use ($count): array {
			parse_str($query, $params);
			$offset = (int) ($params['pageToken'] ?? 0);
			$items = [];
			for ($i = $offset; $i < min($offset + 2, $count); $i++) {
				$items[] = ['id' => "e$i", 'start' => ['date' => '2027-06-10'], 'end' => ['date' => '2027-06-11']];
			}
			return ['items' => $items] + ($offset + 2 < $count ? ['nextPageToken' => (string) ($offset + 2)] : []);
		},
	]);
}


test('truncated list is marked', function () {
	$list = function (int $count, int $maxResults): array {
		$result = createServer($count)->createTools()->listEvents(maxResults: $maxResults);
		return [array_column($result['events'], 'id'), $result['truncated']];
	};
	Assert::same([['e0', 'e1', 'e2'], true], $list(5, 3));
	Assert::same([['e0', 'e1', 'e2', 'e3'], true], $list(5, 4));
	Assert::same([['e0', 'e1', 'e2', 'e3', 'e4'], false], $list(5, 5));
	Assert::same([['e0'], false], $list(1, 5));
	Assert::same([[], false], $list(0, 5));
});


test('bounds without an offset are in the time zone of the user', function () {
	$server = createServer(0);
	$server->createTools()->listEvents(timeMin: '2027-06-10', timeMax: '2027-06-11T00:00:00Z', query: 'x');
	parse_str(end($server->log)[2], $params);
	Assert::same('2027-06-10T00:00:00+02:00', $params['timeMin']);
	Assert::same('2027-06-11T00:00:00+00:00', $params['timeMax']);
	Assert::same('x', $params['q']);
});


test('properties of an event', function () {
	$server = new CalendarServer([
		'GET calendars/primary/events' => ['items' => [[
			'id' => 'e1_20270610',
			'recurringEventId' => 'e1',
			'summary' => 'Meeting',
			'start' => ['dateTime' => '2027-06-10T09:00:00+02:00'],
			'end' => ['dateTime' => '2027-06-10T10:00:00+02:00'],
			'location' => 'Prague',
			'description' => 'Agenda',
			'hangoutLink' => 'https://meet.google.com/abc',
			'status' => 'confirmed',
			'organizer' => ['email' => 'boss@example.com'],
			'attendees' => [['email' => 'a@example.com', 'displayName' => 'A', 'responseStatus' => 'accepted']],
		]]],
	]);
	Assert::same([
		'untrustedContent' => true,
		'calendarId' => 'primary',
		'truncated' => false,
		'events' => [[
			'id' => 'e1_20270610',
			'recurringEventId' => 'e1',
			'summary' => 'Meeting',
			'start' => '2027-06-10T09:00:00+02:00',
			'end' => '2027-06-10T10:00:00+02:00',
			'location' => 'Prague',
			'description' => 'Agenda',
			'hangoutLink' => 'https://meet.google.com/abc',
			'status' => 'confirmed',
			'organizer' => 'boss@example.com',
			'attendees' => [['email' => 'a@example.com', 'displayName' => 'A', 'responseStatus' => 'accepted']],
		]],
	], $server->createTools()->listEvents());
});
