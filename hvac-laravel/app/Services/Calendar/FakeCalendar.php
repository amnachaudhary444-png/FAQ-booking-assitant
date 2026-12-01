<?php

namespace App\Services\Calendar;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * In-app calendar for local demos, automated tests and evals.
 * Events live in the cache store, so they survive between requests.
 * Never use this in production: CALENDAR_DRIVER=google.
 */
class FakeCalendar implements CalendarGateway
{
    private const KEY = 'fake_calendar_events';

    /** Set true in a test to simulate Google being down. */
    public bool $failOnCreate = false;

    public function busyIntervals(CarbonInterface $from, CarbonInterface $to): array
    {
        $busy = [];
        foreach ($this->events() as $event) {
            $start = Carbon::parse($event['start'])->setTimezone($from->getTimezone());
            $end = Carbon::parse($event['end'])->setTimezone($from->getTimezone());
            if ($start < $to && $end > $from) {
                $busy[] = [$start, $end];
            }
        }

        return $busy;
    }

    public function createEvent(string $title, string $description, CarbonInterface $start, CarbonInterface $end): string
    {
        if ($this->failOnCreate) {
            throw new CalendarException('Simulated Google Calendar outage.');
        }

        $id = 'fake_'.Str::lower(Str::random(12));
        $events = $this->events();
        $events[] = [
            'id' => $id,
            'title' => $title,
            'description' => $description,
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
        ];
        Cache::forever(self::KEY, $events);

        return $id;
    }

    /** Add a busy block (tests/evals). */
    public function block(CarbonInterface $start, CarbonInterface $end, string $title = 'Busy'): void
    {
        $this->createEvent($title, '', $start, $end);
    }

    /** @return list<array<string, string>> */
    public function events(): array
    {
        return Cache::get(self::KEY, []);
    }

    public function clear(): void
    {
        Cache::forget(self::KEY);
    }
}
