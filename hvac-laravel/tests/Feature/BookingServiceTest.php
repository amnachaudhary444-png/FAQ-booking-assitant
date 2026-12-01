<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Callback;
use App\Services\Booking\BookingService;
use Tests\TestCase;

class BookingServiceTest extends TestCase
{
    private function service(): BookingService
    {
        return app(BookingService::class);
    }

    public function test_free_slot_is_available(): void
    {
        $r = $this->service()->checkAvailability('2026-12-02', '10:00', '1 Ton');
        $this->assertTrue($r['available']);
        $this->assertSame('Wednesday', $r['day']);
        $this->assertSame(3, $r['blocked_hours']);
    }

    public function test_busy_slot_returns_free_alternatives(): void
    {
        $this->calendar->block($this->at('2026-12-02 09:00'), $this->at('2026-12-02 15:00'));

        $r = $this->service()->checkAvailability('2026-12-02', '11:00', '1 Ton');

        $this->assertFalse($r['available']);
        $this->assertSame('This time is already booked.', $r['reason']);
        $this->assertSame(['15:00', '16:00', '17:00'], array_column(array_slice($r['alternatives'], 0, 3), 'time'));
        $this->assertSame('2026-12-03', $r['alternatives'][3]['date']);
    }

    public function test_sunday_is_closed_and_alternatives_skip_it(): void
    {
        $r = $this->service()->checkAvailability('2026-12-06', '11:00', '1 Ton');
        $this->assertFalse($r['available']);
        $this->assertStringContainsString('Closed on Sunday', $r['reason']);
        $this->assertSame('Monday', $r['alternatives'][0]['day']);
    }

    public function test_booking_is_confirmed_only_with_a_calendar_event(): void
    {
        $r = $this->service()->book('Ali Khan', '0300-1234567', 'House 12, Street 4, Okara', '1.5 Ton', '2026-12-02', '10:00');

        $this->assertSame('confirmed', $r['status']);
        $this->assertTrue($r['booked']);
        $appointment = Appointment::find($r['appointment_id']);
        $this->assertSame('confirmed', $appointment->status);
        $this->assertSame('03001234567', $appointment->phone);
        $this->assertNotEmpty($appointment->google_event_id);

        $events = $this->calendar->events();
        $this->assertCount(1, $events);
        $this->assertSame($appointment->google_event_id, $events[0]['id']);
        $this->assertStringContainsString('2026-12-02T14:00', $events[0]['end']); // 1.5 Ton = 4 hours
    }

    public function test_calendar_failure_means_not_booked(): void
    {
        $this->calendar->failOnCreate = true;

        $r = $this->service()->book('Ali Khan', '03001234567', 'House 12, Okara', '1 Ton', '2026-12-02', '10:00');

        $this->assertSame('failed', $r['status']);
        $this->assertFalse($r['booked']);
        $this->assertSame('failed', Appointment::find($r['appointment_id'])->status);
        $this->assertNull(Appointment::find($r['appointment_id'])->google_event_id);
        $this->assertSame(0, Appointment::where('status', 'confirmed')->count());
    }

    public function test_cannot_book_a_taken_slot(): void
    {
        $this->service()->book('Ali', '03001234567', 'House 1, Okara', '1 Ton', '2026-12-02', '10:00');
        $r = $this->service()->book('Sara', '03111234567', 'House 2, Okara', '1 Ton', '2026-12-02', '11:00');

        $this->assertSame('unavailable', $r['status']);
        $this->assertFalse($r['booked']);
        $this->assertCount(1, $this->calendar->events());
    }

    public function test_same_customer_same_slot_is_not_double_booked(): void
    {
        $a = $this->service()->book('Ali', '03001234567', 'House 1, Okara', '1 Ton', '2026-12-02', '10:00');
        $b = $this->service()->book('Ali', '+923001234567', 'House 1, Okara', '1 Ton', '2026-12-02', '10:00');

        $this->assertSame($a['appointment_id'], $b['appointment_id']);
        $this->assertTrue($b['already_booked']);
        $this->assertCount(1, $this->calendar->events());
    }

    public function test_invalid_details_are_rejected(): void
    {
        $r = $this->service()->book('A', '123', 'x', '2 Ton', '2026-12-02', '10:00');
        $this->assertSame('invalid', $r['status']);
        $this->assertSame(['name', 'phone', 'address', 'tonnage'], array_keys($r['errors']));
        $this->assertSame(0, Appointment::count());
    }

    public function test_request_callback_saves_for_the_team(): void
    {
        $r = $this->service()->requestCallback('Bilal', '0321 7654321', 'Asks about gas refill price');

        $this->assertTrue($r['saved']);
        $this->assertDatabaseHas('callbacks', ['phone' => '03217654321', 'status' => 'open']);
        $this->assertFalse($this->service()->requestCallback('Bilal', 'no phone', 'x')['saved']);
        $this->assertSame(1, Callback::count());
    }
}
