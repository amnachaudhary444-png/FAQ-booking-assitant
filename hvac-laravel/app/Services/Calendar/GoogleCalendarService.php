<?php

namespace App\Services\Calendar;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Google\Service\Calendar\FreeBusyRequest;
use Google\Service\Calendar\FreeBusyRequestItem;
use Spatie\GoogleCalendar\Event;
use Spatie\GoogleCalendar\GoogleCalendarFactory;
use Throwable;

/**
 * Google Calendar through spatie/laravel-google-calendar.
 *
 * Free/busy uses Google's freebusy.query endpoint, so any event on the
 * business calendar (bookings, holidays, personal blocks added by the
 * owner) makes that time busy.
 */
class GoogleCalendarService implements CalendarGateway
{
    public function __construct(private readonly ?string $calendarId = null) {}

    public function busyIntervals(CarbonInterface $from, CarbonInterface $to): array
    {
        $calendarId = $this->calendarId();

        try {
            $service = GoogleCalendarFactory::createForCalendarId($calendarId)->getService();

            $request = new FreeBusyRequest;
            $request->setTimeMin($from->toRfc3339String());
            $request->setTimeMax($to->toRfc3339String());
            $request->setTimeZone($from->getTimezone()->getName());
            $item = new FreeBusyRequestItem;
            $item->setId($calendarId);
            $request->setItems([$item]);

            $response = $service->freebusy->query($request);
        } catch (Throwable $e) {
            throw new CalendarException('Google Calendar free/busy check failed: '.$e->getMessage(), 0, $e);
        }

        $calendar = $response->getCalendars()[$calendarId] ?? null;
        if ($calendar === null) {
            throw new CalendarException("Calendar {$calendarId} missing from free/busy response.");
        }
        if (! empty($calendar->getErrors())) {
            throw new CalendarException('Google Calendar returned errors: '.json_encode($calendar->getErrors()));
        }

        $tz = $from->getTimezone();
        $busy = [];
        foreach ($calendar->getBusy() as $period) {
            $busy[] = [
                Carbon::parse($period->getStart())->setTimezone($tz),
                Carbon::parse($period->getEnd())->setTimezone($tz),
            ];
        }

        return $busy;
    }

    public function createEvent(string $title, string $description, CarbonInterface $start, CarbonInterface $end): string
    {
        try {
            $event = Event::create([
                'name' => $title,
                'description' => $description,
                'startDateTime' => Carbon::instance($start),
                'endDateTime' => Carbon::instance($end),
            ], $this->calendarId());
        } catch (Throwable $e) {
            throw new CalendarException('Google Calendar event creation failed: '.$e->getMessage(), 0, $e);
        }

        if (empty($event->id)) {
            throw new CalendarException('Google Calendar returned an event without an id.');
        }

        return $event->id;
    }

    private function calendarId(): string
    {
        $id = $this->calendarId ?? config('google-calendar.calendar_id');
        if (empty($id)) {
            throw new CalendarException('GOOGLE_CALENDAR_ID is not set.');
        }

        return $id;
    }
}
