<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


/** @return array<string, mixed>  the event sent to the API */
function create(string $start, string $end, mixed ...$args): array
{
	$server = new CalendarServer([
		'POST calendars/primary/events' => [
			'id' => 'e1',
			'start' => ['dateTime' => '2027-06-10T09:00:00+02:00'],
			'end' => ['dateTime' => '2027-06-10T10:00:00+02:00'],
		],
	]);
	$result = $server->createTools()->createEvent('Meeting', $start, $end, ...$args);
	Assert::same('e1', $result['id']);
	return $server->log[0][3];
}


test('reminder', function () {
	$create = fn(mixed ...$args) => create('2027-06-10T09:00:00+02:00', '2027-06-10T10:00:00+02:00', ...$args)['reminders'] ?? null;
	Assert::null($create());
	Assert::same(['useDefault' => false, 'overrides' => []], $create(reminderMinutes: 0));
	Assert::same(
		['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 30]]],
		$create(reminderMinutes: 30),
	);
});
