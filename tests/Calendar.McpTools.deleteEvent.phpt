<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/CalendarServer.php';


test('the event is deleted without notifying attendees', function () {
	$server = new CalendarServer([
		'DELETE calendars/primary/events/e1' => [],
		'DELETE calendars/work/events/e2' => [],
	]);
	Assert::same(['deleted' => 'e1'], $server->createTools()->deleteEvent('e1'));
	Assert::same(['deleted' => 'e2'], $server->createTools()->deleteEvent('e2', 'work'));
	Assert::same([
		['DELETE', 'calendars/primary/events/e1', 'sendUpdates=none', null],
		['DELETE', 'calendars/work/events/e2', 'sendUpdates=none', null],
	], $server->log);
});
