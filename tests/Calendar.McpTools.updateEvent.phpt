<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


function createServer(string $calendarId = 'primary'): CalendarServer
{
	return new CalendarServer([
		'GET users/me/settings/timezone' => ['value' => 'America/New_York'],
		"PATCH calendars/$calendarId/events/e1" => [
			'id' => 'e1',
			'start' => ['dateTime' => '2027-06-10T09:30:00+02:00'],
			'end' => ['dateTime' => '2027-06-10T18:00:00+02:00'],
		],
	]);
}


/** @return array<string, mixed>  the change sent to the API */
function update(mixed ...$args): array
{
	$server = createServer();
	$result = $server->createTools()->updateEvent('e1', ...$args);
	Assert::true($result['untrustedContent']);
	Assert::same('2027-06-10T18:00:00+02:00', $result['event']['end']);
	[, , $query, $body] = end($server->log);
	Assert::same('sendUpdates=none', $query);
	return $body;
}


test('only the given properties are sent, an empty one is removed', function () {
	Assert::same(['summary' => 'Lunch'], update(summary: 'Lunch'));
	Assert::same(['location' => ''], update(location: ''));
	Assert::same(['description' => ''], update(description: ''));
	Assert::same(['end' => ['dateTime' => '2027-06-10T18:00:00+02:00']], update(end: '2027-06-10T18:00:00+02:00'));
	Assert::equal(
		[
			'summary' => 'Lunch',
			'location' => 'Prague',
			'description' => 'Menu',
			'start' => ['dateTime' => '2027-06-10T12:00:00+02:00'],
			'end' => ['dateTime' => '2027-06-10T13:00:00+02:00'],
		],
		update('Lunch', 'Prague', 'Menu', '2027-06-10T12:00:00+02:00', '2027-06-10T13:00:00+02:00'),
	);
});


test('the time zone applies to both bounds', function () {
	Assert::equal([
		'start' => ['dateTime' => '2027-06-10T08:30:00+02:00', 'timeZone' => 'Europe/Prague'],
		'end' => ['dateTime' => '2027-06-10T18:00:00+02:00', 'timeZone' => 'Europe/Prague'],
	], update(start: '2027-06-10T08:30', end: '2027-06-10T18:00', timeZone: 'Europe/Prague'));
	Assert::same(
		['start' => ['dateTime' => '2027-06-10T08:30:00-04:00', 'timeZone' => 'America/New_York']],
		update(start: '2027-06-10T08:30'),
	);
});


test('dates move an all-day event', function () {
	Assert::same(['start' => ['date' => '2027-06-10']], update(start: '2027-06-10'));
	Assert::same(['end' => ['date' => '2027-06-12']], update(end: '2027-06-12'));
	Assert::exception(
		fn() => update(start: '2027-06-10', end: '2027-06-10T18:00'),
		InvalidArgumentException::class,
		'Pass start and end both as dates (an all-day event) or both as times.',
	);
});


test('another calendar', function () {
	$server = createServer('work');
	$server->createTools()->updateEvent('e1', summary: 'Lunch', calendarId: 'work');
	Assert::same('calendars/work/events/e1', $server->log[0][1]);
});


test('a call that would change nothing or remove what an event needs is refused', function () {
	Assert::exception(
		fn() => update(),
		InvalidArgumentException::class,
		'Pass at least one of summary, location, description, start and end.',
	);
	Assert::exception(fn() => update(summary: ' '), InvalidArgumentException::class, 'summary must not be empty.');
	Assert::exception(
		fn() => update(end: ''),
		InvalidArgumentException::class,
		"Invalid end '', expected an existing time in ISO 8601, e.g. '2026-06-01T10:00:00+02:00'.",
	);
});


test('methods of the manager changing a single property', function () {
	$server = createServer();
	$manager = $server->createManager();
	$manager->updateSummary('e1', 'Lunch');
	$manager->updateDescription('e1', 'Menu');
	$manager->updateTime('e1', start: new DateTimeImmutable('2027-06-10T12:00:00+02:00'));
	Assert::same([
		['summary' => 'Lunch'],
		['description' => 'Menu'],
		['start' => ['dateTime' => '2027-06-10T12:00:00+02:00']],
	], array_column($server->log, 3));
});
