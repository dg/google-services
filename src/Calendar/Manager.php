<?php declare(strict_types=1);

namespace DG\Google\Calendar;

use Google;
use Google\Service\Calendar;
use Google\Service\Calendar\{Event as GoogleEvent, EventAttendee};
use function count;


class Manager
{
	public const PrimaryCalendar = 'primary';
	private readonly Calendar $service;
	private ?\DateTimeZone $timeZone = null;


	public function __construct(
		Google\Client $client,
		private readonly string $calendarId = self::PrimaryCalendar,
	) {
		$this->service = new Calendar($client);
	}


	public function createEvent(Event $event, ?string $calendarId = null): GoogleEvent
	{
		$calendarId ??= $this->calendarId;
		$blueprint = new GoogleEvent;
		$blueprint->setSummary($event->summary);
		$blueprint->setStart(self::eventDateTime($event->start, $event->allDay));
		$blueprint->setEnd(self::eventDateTime($event->end, $event->allDay));
		if ($event->location !== null) {
			$blueprint->setLocation($event->location);
		}
		if ($event->description !== null) {
			$blueprint->setDescription($event->description);
		}
		$blueprint->setGuestsCanInviteOthers(false);
		$blueprint->setGuestsCanSeeOtherGuests(false);

		if ($event->reminder === false) {
			$blueprint->setReminders(new Calendar\EventReminders(['useDefault' => false, 'overrides' => []]));
		} elseif ($event->reminder) {
			$reminder = new Calendar\EventReminder;
			$reminder->method = 'popup';
			$now = new \DateTimeImmutable('', new \DateTimeZone('UTC'));
			$reminder->minutes = (int) round(($now->modify($event->reminder)->getTimestamp() - $now->getTimestamp()) / 60);
			$blueprint->setReminders(new Calendar\EventReminders(['useDefault' => false, 'overrides' => [$reminder]]));
		}

		if ($event->repeatCount > 1) {
			$rrule = 'RRULE:FREQ=DAILY';
			if ($event->repeatIntervalDays > 1) {
				$rrule .= ';INTERVAL=' . $event->repeatIntervalDays;
			}
			$rrule .= ';COUNT=' . $event->repeatCount;
			$blueprint->setRecurrence([$rrule]);
		}

		$options = [];
		if ($event->createMeeting) {
			$blueprint->setConferenceData(new Calendar\ConferenceData([
				'createRequest' => new Calendar\CreateConferenceRequest([
					'requestId' => bin2hex(random_bytes(8)),
					'conferenceSolutionKey' => new Calendar\ConferenceSolutionKey(['type' => 'hangoutsMeet']),
				]),
			]));
			$options['conferenceDataVersion'] = 1; // without it the API ignores conference data
		}

		return $this->service->events->insert($calendarId, $blueprint, $options);
	}


	/**
	 * Builds an EventDateTime whose `dateTime` carries the offset (RFC 3339). `timeZone` is set only
	 * when the datetime's zone is a real IANA name: a datetime built from an offset string reports its
	 * zone as a numeric offset ("+02:00") or an abbreviation ("Z"), which Calendar's `timeZone` field
	 * rejects (it wants an IANA identifier and needs one for recurrence). In that case the offset already
	 * lives in `dateTime`, so `timeZone` is omitted rather than filled with an invalid value.
	 */
	private static function eventDateTime(\DateTimeInterface $dt, bool $allDay = false): Calendar\EventDateTime
	{
		if ($allDay) {
			return new Calendar\EventDateTime(['date' => $dt->format('Y-m-d')]);
		}
		$data = ['dateTime' => $dt->format(\DateTimeInterface::RFC3339)];
		$zone = $dt->getTimezone();
		if ($zone->getLocation() !== false) { // only an IANA zone has a location
			$data['timeZone'] = $zone->getName();
		}
		return new Calendar\EventDateTime($data);
	}


	/**
	 * @param  string[]  $emails
	 * @return list<string>  those who were not attending yet
	 */
	public function addAttendees(
		string $eventId,
		array $emails,
		bool $sendNotifications = false,
		?string $calendarId = null,
	): array
	{
		$calendarId ??= $this->calendarId;
		$event = $this->service->events->get($calendarId, $eventId);
		$existing = $event->getAttendees() ?? [];
		$existingEmails = [];
		foreach ($existing as $attendee) {
			if ($attendee instanceof EventAttendee && $attendee->getEmail()) {
				$existingEmails[strtolower($attendee->getEmail())] = true;
			}
		}

		$newEmails = array_keys(array_diff_key($this->normalizeEmails($emails), $existingEmails));
		$newAttendees = array_map(
			static fn(string $email) => new EventAttendee(['email' => $email]),
			$newEmails,
		);

		if (!$newAttendees) {
			return [];
		}

		$merged = [...$existing, ...$newAttendees];

		if (!$sendNotifications || !$existing) {
			$event->setAttendees($merged);
			$this->service->events->update($calendarId, $eventId, $event, ['sendUpdates' => $sendNotifications ? 'all' : 'none']);
			return $newEmails;
		}

		// Google's sendUpdates=all would notify everyone on the event. Detach the old crowd silently,
		// invite the newcomers alone (so only they receive the email), then restore the full list silently.
		// try/finally guarantees the restore even if the invitation step fails.
		$update = fn(string $sendUpdates) => $this->service->events->update($calendarId, $eventId, $event, ['sendUpdates' => $sendUpdates]);

		$event->setAttendees([]);
		$update('none');
		try {
			$event->setAttendees($newAttendees);
			$update('all');
		} finally {
			$event->setAttendees($merged);
			$update('none');
		}
		return $newEmails;
	}


	/**
	 * @param  string[]  $emails
	 * @return list<string>  those who were attending
	 */
	public function removeAttendees(string $eventId, array $emails, ?string $calendarId = null): array
	{
		$calendarId ??= $this->calendarId;
		$event = $this->service->events->get($calendarId, $eventId);
		$emails = $this->normalizeEmails($emails);
		$attendees = $event->getAttendees() ?? [];
		$removed = [];
		foreach ($attendees as $key => $attendee) {
			if ($attendee instanceof EventAttendee
				&& $attendee->getEmail()
				&& isset($emails[strtolower($attendee->getEmail())])
			) {
				unset($attendees[$key]);
				$removed[] = $attendee->getEmail();
			}
		}

		if (!$removed) {
			return [];
		}

		$event->setAttendees(array_values($attendees));
		$updateOptions = ['sendUpdates' => 'none'];
		$this->service->events->update($calendarId, $eventId, $event, $updateOptions);
		return $removed;
	}


	public function getEvent(string $eventId, ?string $calendarId = null): GoogleEvent
	{
		return $this->service->events->get($calendarId ?? $this->calendarId, $eventId);
	}


	/**
	 * Lists events ordered by start time, with recurring events expanded into single instances.
	 * timeMin is inclusive, timeMax exclusive; pass null to leave a bound open. $query maps to
	 * Google's free-text event search. Results are capped at $maxResults across all pages.
	 * @return list<GoogleEvent>
	 */
	public function getEvents(
		?\DateTimeInterface $timeMin = null,
		?\DateTimeInterface $timeMax = null,
		?string $query = null,
		?string $calendarId = null,
		int $maxResults = 250,
	): array
	{
		$params = [
			'singleEvents' => true,
			'orderBy' => 'startTime',
			'maxResults' => min($maxResults, 2500),
		];
		if ($timeMin !== null) {
			$params['timeMin'] = $timeMin->format(\DateTimeInterface::RFC3339);
		}
		if ($timeMax !== null) {
			$params['timeMax'] = $timeMax->format(\DateTimeInterface::RFC3339);
		}
		if ($query !== null && trim($query) !== '') {
			$params['q'] = $query;
		}

		$calendarId ??= $this->calendarId;
		$events = [];
		$pageToken = null;
		do {
			if ($pageToken !== null) {
				$params['pageToken'] = $pageToken;
			}
			$response = $this->service->events->listEvents($calendarId, $params);
			foreach ($response->getItems() as $event) {
				$events[] = $event;
				if (count($events) >= $maxResults) {
					return $events;
				}
			}
			$pageToken = $response->getNextPageToken();
		} while ($pageToken !== null);

		return $events;
	}


	/**
	 * Lists the calendars the authenticated user can access (primary, shared, subscribed).
	 * @return list<Calendar\CalendarListEntry>
	 */
	public function getCalendars(): array
	{
		$calendars = [];
		$pageToken = null;
		do {
			$params = $pageToken !== null ? ['pageToken' => $pageToken] : [];
			$response = $this->service->calendarList->listCalendarList($params);
			foreach ($response->getItems() as $entry) {
				$calendars[] = $entry;
			}
			$pageToken = $response->getNextPageToken();
		} while ($pageToken !== null);

		return $calendars;
	}


	/**
	 * Returns the time zone the user has set in Google Calendar.
	 */
	public function getTimeZone(): \DateTimeZone
	{
		return $this->timeZone ??= new \DateTimeZone($this->service->settings->get('timezone')->getValue());
	}


	/**
	 * Changes the given properties of an event, null keeps the property as it is. An all-day event cannot be turned
	 * into a timed one or vice versa, $allDay only tells which one it is.
	 */
	public function updateEvent(
		string $eventId,
		?string $summary = null,
		?string $location = null,
		?string $description = null,
		?\DateTimeInterface $start = null,
		?\DateTimeInterface $end = null,
		bool $allDay = false,
		?string $calendarId = null,
	): GoogleEvent
	{
		$patch = new GoogleEvent;
		if ($summary !== null) {
			$patch->setSummary($summary);
		}
		if ($location !== null) {
			$patch->setLocation($location);
		}
		if ($description !== null) {
			$patch->setDescription($description);
		}
		if ($start !== null) {
			$patch->setStart(self::eventDateTime($start, $allDay));
		}
		if ($end !== null) {
			$patch->setEnd(self::eventDateTime($end, $allDay));
		}
		return $this->service->events->patch($calendarId ?? $this->calendarId, $eventId, $patch, [
			'sendUpdates' => 'none',
		]);
	}


	/** Changes the start and/or end of a timed event; null keeps the bound as it is. */
	public function updateTime(
		string $eventId,
		?\DateTimeInterface $start = null,
		?\DateTimeInterface $end = null,
		?string $calendarId = null,
	): GoogleEvent
	{
		return $this->updateEvent($eventId, start: $start, end: $end, calendarId: $calendarId);
	}


	public function updateDescription(string $eventId, string $description, ?string $calendarId = null): void
	{
		$this->updateEvent($eventId, description: $description, calendarId: $calendarId);
	}


	public function updateSummary(string $eventId, string $summary, ?string $calendarId = null): void
	{
		$this->updateEvent($eventId, summary: $summary, calendarId: $calendarId);
	}


	public function deleteEvent(string $eventId, ?string $calendarId = null): void
	{
		$this->service->events->delete($calendarId ?? $this->calendarId, $eventId, [
			'sendUpdates' => 'none',
		]);
	}


	/**
	 * @param  string[]  $emails
	 * @return array<string, true>
	 */
	private function normalizeEmails(array $emails): array
	{
		$res = [];
		foreach ($emails as $email) {
			$normalized = strtolower(trim($email));
			if (!filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
				// Fail loudly and consistently with the rest of the codebase. A trigger_error warning is
				// invisible over the MCP transport, and silently dropping the address would quietly invite
				// or remove the wrong set of attendees.
				throw new \InvalidArgumentException("Invalid email address: $email");
			}
			$res[$normalized] = true;
		}
		return $res;
	}
}
