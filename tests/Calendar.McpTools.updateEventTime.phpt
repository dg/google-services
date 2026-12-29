<?php declare(strict_types=1);

use DG\Google\Calendar\{Manager, McpTools};
use Google\Service\Calendar;
use Google\Service\Calendar\{Event, EventDateTime};
use Google\Service\Calendar\Resource\Events;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


// Calls the tool over a fake events resource and returns the requests it sends.
$update = static function (mixed ...$args): array {
	$events = new class extends Events {
		public array $sent = [];


		public function __construct()
		{
		}


		public function patch($calendarId, $eventId, Event $postBody, $optParams = [], $expectedClass = null): Event
		{
			$this->sent[] = [$calendarId, $eventId, json_decode(json_encode($postBody->toSimpleObject()), associative: true), $optParams];
			$event = new Event(['id' => $eventId]);
			$event->setStart(new EventDateTime(['dateTime' => '2027-06-10T09:30:00+02:00']));
			$event->setEnd(new EventDateTime(['dateTime' => '2027-06-10T18:00:00+02:00']));
			return $event;
		}
	};

	$ref = new ReflectionClass(Manager::class);
	$manager = $ref->newInstanceWithoutConstructor();
	$service = (new ReflectionClass(Calendar::class))->newInstanceWithoutConstructor();
	$service->events = $events;
	$ref->getProperty('service')->setValue($manager, $service);
	$ref->getProperty('calendarId')->setValue($manager, 'calendar');

	$result = (new McpTools(fn() => $manager))->updateEventTime(...$args);
	Assert::true($result['untrustedContent']);
	Assert::same('2027-06-10T18:00:00+02:00', $result['event']['end']);
	return $events->sent;
};


test('only the given bound is sent, without notifying attendees', function () use ($update) {
	Assert::same(
		[['primary', 'event', ['end' => ['dateTime' => '2027-06-10T18:00:00+02:00']], ['sendUpdates' => 'none']]],
		$update('event', end: '2027-06-10T18:00:00+02:00'),
	);
});


test('the time zone applies to both bounds', function () use ($update) {
	Assert::same(
		[[
			'work',
			'event',
			[
				'start' => ['dateTime' => '2027-06-10T08:30:00+02:00', 'timeZone' => 'Europe/Prague'],
				'end' => ['dateTime' => '2027-06-10T18:00:00+02:00', 'timeZone' => 'Europe/Prague'],
			],
			['sendUpdates' => 'none'],
		]],
		$update('event', '2027-06-10T08:30', '2027-06-10T18:00', 'Europe/Prague', 'work'),
	);
});


test('a call that would change nothing or set the current time is refused', function () use ($update) {
	Assert::exception(fn() => $update('event'), InvalidArgumentException::class, 'Pass start, end or both.');
	Assert::exception(
		fn() => $update('event', end: ''),
		InvalidArgumentException::class,
		"Invalid end '', expected an existing time in ISO 8601, e.g. '2026-06-01T10:00:00+02:00'.",
	);
});
