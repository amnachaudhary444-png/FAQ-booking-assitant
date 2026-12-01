<?php

namespace App\Services\Calendar;

use Carbon\CarbonInterface;

/**
 * The only calendar operations the booking flow needs.
 * Production: GoogleCalendarService. Tests/evals/local demo: FakeCalendar.
 */
interface CalendarGateway
{
    /**
     * Busy intervals between $from and $to.
     *
     * @return list<array{0: CarbonInterface, 1: CarbonInterface}>
     */
    public function busyIntervals(CarbonInterface $from, CarbonInterface $to): array;

    /**
     * Create an event and return its calendar event id.
     *
     * @throws CalendarException when the event could not be created
     */
    public function createEvent(string $title, string $description, CarbonInterface $start, CarbonInterface $end): string;
}
