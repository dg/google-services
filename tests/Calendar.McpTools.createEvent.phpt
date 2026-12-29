<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


/** @return array<string, mixed>  the event sent to the API */
function create(string $start, string $end, mixed ...$args): array
{
	$server = new CalendarServer([
		'GET users/me/settings/timezone' => ['value' => 'America/New_York'],
		'POST calendars/primary/events' => [
			'id' => 'e1',
			'start' => ['dateTime' => '2027-06-10T09:00:00+02:00'],
			'end' => ['dateTime' => '2027-06-10T10:00:00+02:00'],
		],
	]);
	$result = $server->createTools()->createEvent('Meeting', $start, $end, ...$args);
	Assert::same('e1', $result['id']);
	return end($server->log)[3];
}


test('a time without an offset is in the given zone, otherwise in that of the user', function () {
	$event = create('2027-06-10T09:00', '2027-06-10T10:00');
	Assert::same(['dateTime' => '2027-06-10T09:00:00-04:00', 'timeZone' => 'America/New_York'], $event['start']);
	Assert::same(['dateTime' => '2027-06-10T10:00:00-04:00', 'timeZone' => 'America/New_York'], $event['end']);

	$event = create('2027-06-10T09:00', '2027-06-10T10:00', timeZone: 'Europe/Prague');
	Assert::same(['dateTime' => '2027-06-10T09:00:00+02:00', 'timeZone' => 'Europe/Prague'], $event['start']);
});


test('a repeated event always has a time zone, which the API requires', function () {
	$event = create('2027-06-10T09:00:00+02:00', '2027-06-10T10:00:00+02:00', repeatCount: 3);
	Assert::same(['dateTime' => '2027-06-10T03:00:00-04:00', 'timeZone' => 'America/New_York'], $event['start']);
	Assert::same(['dateTime' => '2027-06-10T04:00:00-04:00', 'timeZone' => 'America/New_York'], $event['end']);
	Assert::same(['RRULE:FREQ=DAILY;COUNT=3'], $event['recurrence']);
});


test('a time with an offset takes the given zone', function () {
	Assert::same(['dateTime' => '2027-06-10T09:00:00+02:00'], create('2027-06-10T09:00:00+02:00', '2027-06-10T10:00:00+02:00')['start']);
	Assert::same(
		['dateTime' => '2027-06-10T09:00:00+02:00', 'timeZone' => 'Europe/Prague'],
		create('2027-06-10T07:00:00Z', '2027-06-10T08:00:00Z', timeZone: 'Europe/Prague')['start'],
	);
});


test('dates create an all-day event', function () {
	$event = create('2027-06-10', '2027-06-11');
	Assert::same([['date' => '2027-06-10'], ['date' => '2027-06-11']], [$event['start'], $event['end']]);
	Assert::exception(
		fn() => create('2027-06-10', '2027-06-11T10:00'),
		InvalidArgumentException::class,
		'Pass start and end both as dates (an all-day event) or both as times.',
	);
});


test('invalid times are refused', function () {
	foreach (['2027-02-30T10:00', 'tomorrow', '10:00', '2027-06-10 +1 day', 'nonsense', ''] as $time) {
		Assert::exception(
			fn() => create($time, '2027-06-10T10:00'),
			InvalidArgumentException::class,
			"Invalid start '$time', expected an existing time in ISO 8601, e.g. '2026-06-01T10:00:00+02:00'.",
		);
	}
	Assert::exception(
		fn() => create('2027-02-30', '2027-03-01'),
		InvalidArgumentException::class,
		"Invalid start '2027-02-30', expected an existing time in ISO 8601, e.g. '2026-06-01T10:00:00+02:00'.",
	);
	Assert::exception(
		fn() => create('2027-06-10T09:00', '2027-06-10T10:00', timeZone: 'Praha'),
		InvalidArgumentException::class,
		"Unknown time zone 'Praha', expected an IANA name, e.g. 'Europe/Prague'.",
	);
});


test('reminder', function () {
	$create = fn(mixed ...$args) => create('2027-06-10T09:00:00+02:00', '2027-06-10T10:00:00+02:00', ...$args)['reminders'] ?? null;
	Assert::null($create());
	Assert::same(['useDefault' => false, 'overrides' => []], $create(reminderMinutes: 0));
	Assert::same(
		['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 30]]],
		$create(reminderMinutes: 30),
	);
});
