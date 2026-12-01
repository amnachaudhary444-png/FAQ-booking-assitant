<?php

namespace Tests;

use App\Services\Calendar\CalendarGateway;
use App\Services\Calendar\FakeCalendar;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected FakeCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'logging.channels.chat' => config('logging.channels.null'),
            'logging.channels.handover' => config('logging.channels.null'),
        ]);

        // Tuesday 1 Dec 2026, 10:00 in Okara.
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Karachi'));

        $this->calendar = new FakeCalendar;
        $this->calendar->clear();
        $this->app->instance(CalendarGateway::class, $this->calendar);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function at(string $dateTime): Carbon
    {
        return Carbon::parse($dateTime, 'Asia/Karachi');
    }
}
