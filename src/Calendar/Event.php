<?php declare(strict_types=1);

namespace DG\Google\Calendar;


class Event
{
	/** Only the dates of $start and $end count, the end is exclusive */
	public bool $allDay = false;
	public ?string $location = null;
	public ?string $description = null;

	/** Popup reminder as time before the start, e.g. '+30 minutes'; false = none, null = default reminders of the calendar */
	public string|false|null $reminder = null;
	public bool $createMeeting = false;
	public int $repeatCount = 1;

	/** Repeat interval in days, if $repeatCount > 1. E.g., 1 = every day, 2 = every other day. */
	public int $repeatIntervalDays = 1;


	public function __construct(
		public string $summary,
		public \DateTimeInterface $start,
		public \DateTimeInterface $end,
	) {
	}
}
