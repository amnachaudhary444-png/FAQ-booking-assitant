<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\Callback;
use App\Services\Calendar\CalendarException;
use App\Services\Calendar\CalendarGateway;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The three operations behind the assistant's tools and the booking form.
 * Every result is a plain array so it can be returned to the model as JSON.
 */
class BookingService
{
    public function __construct(
        private readonly CalendarGateway $calendar,
        private readonly BusinessRules $rules,
    ) {}

    public function rules(): BusinessRules
    {
        return $this->rules;
    }

    /**
     * check_availability(date, time[, tonnage])
     *
     * @return array<string, mixed>
     */
    public function checkAvailability(string $date, string $time, ?string $tonnage = null): array
    {
        $tonnageNorm = BusinessRules::normalizeTonnage($tonnage);
        if ($tonnage !== null && $tonnage !== '' && $tonnageNorm === null) {
            return ['available' => false, 'error' => 'invalid_tonnage', 'message' => 'Tonnage must be "1 Ton" or "1.5 Ton".'];
        }

        $start = $this->rules->parseStart($date, $time);
        if ($start === null) {
            return ['available' => false, 'error' => 'invalid_format', 'message' => 'Use date YYYY-MM-DD and 24-hour time HH:MM.'];
        }

        $base = [
            'date' => $start->format('Y-m-d'),
            'day' => $start->format('l'),
            'time' => $start->format('H:i'),
            'time_12h' => $start->format('g:i A'),
            'tonnage' => $tonnageNorm,
            'blocked_hours' => $this->rules->slotHours($tonnageNorm),
        ];

        if ($why = $this->rules->violation($start, $tonnageNorm)) {
            return $base + [
                'available' => false,
                'reason' => $why,
                'alternatives' => $this->safeAlternatives($start, $tonnageNorm),
            ];
        }

        try {
            $free = $this->isFree($start, $tonnageNorm);
        } catch (CalendarException $e) {
            Log::warning('check_availability calendar error', ['error' => $e->getMessage()]);

            return $base + [
                'available' => false,
                'error' => 'calendar_unavailable',
                'message' => 'The calendar could not be checked right now. Offer a callback (request_callback).',
            ];
        }

        if (! $free) {
            return $base + [
                'available' => false,
                'reason' => 'This time is already booked.',
                'alternatives' => $this->safeAlternatives($start, $tonnageNorm),
            ];
        }

        return $base + ['available' => true];
    }

    /**
     * book_appointment(name, phone, address, tonnage, date, time)
     *
     * Confirmed ONLY when the Google Calendar event is created.
     *
     * @return array<string, mixed>
     */
    public function book(
        string $name,
        string $phone,
        string $address,
        string $tonnage,
        string $date,
        string $time,
        string $source = 'chat',
    ): array {
        $name = trim(strip_tags($name));
        $address = trim(strip_tags($address));
        $phoneNorm = BusinessRules::normalizePhone($phone);
        $tonnageNorm = BusinessRules::normalizeTonnage($tonnage);

        $errors = [];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Name is required.';
        }
        if ($phoneNorm === null) {
            $errors['phone'] = 'A valid Pakistani phone number is required, e.g. 03001234567.';
        }
        if (mb_strlen($address) < 5 || mb_strlen($address) > 500) {
            $errors['address'] = 'A complete address is required.';
        }
        if ($tonnageNorm === null) {
            $errors['tonnage'] = 'Tonnage must be "1 Ton" or "1.5 Ton".';
        }
        $start = $this->rules->parseStart($date, $time);
        if ($start === null) {
            $errors['date'] = 'Use date YYYY-MM-DD and 24-hour time HH:MM.';
        }
        if ($errors) {
            return ['status' => 'invalid', 'booked' => false, 'errors' => $errors];
        }

        if ($why = $this->rules->violation($start, $tonnageNorm)) {
            return ['status' => 'unavailable', 'booked' => false, 'reason' => $why];
        }

        // One booking at a time per day, so two visitors can't take the same slot.
        $lock = Cache::lock('booking:'.$start->format('Y-m-d'), 20);
        if (! $lock->block(10)) {
            return ['status' => 'failed', 'booked' => false, 'reason' => 'The system is busy. Please try again in a moment.'];
        }

        try {
            // Same customer, same slot, already confirmed -> don't double-book.
            $existing = Appointment::query()
                ->where('phone', $phoneNorm)
                ->whereDate('date', $start->format('Y-m-d'))
                ->where('time', $start->format('H:i:s'))
                ->where('status', Appointment::STATUS_CONFIRMED)
                ->first();
            if ($existing) {
                return $this->confirmedResult($existing, $start, $tonnageNorm, alreadyBooked: true);
            }

            try {
                if (! $this->isFree($start, $tonnageNorm)) {
                    return [
                        'status' => 'unavailable',
                        'booked' => false,
                        'reason' => 'This time was just taken.',
                        'alternatives' => $this->safeAlternatives($start, $tonnageNorm),
                    ];
                }
            } catch (CalendarException $e) {
                Log::warning('book_appointment free/busy error', ['error' => $e->getMessage()]);

                return ['status' => 'failed', 'booked' => false, 'reason' => 'Calendar unavailable. Offer a callback (request_callback).'];
            }

            $appointment = Appointment::create([
                'name' => $name,
                'phone' => $phoneNorm,
                'address' => $address,
                'tonnage' => $tonnageNorm,
                'date' => $start->format('Y-m-d'),
                'time' => $start->format('H:i:s'),
                'status' => Appointment::STATUS_PENDING,
                'source' => $source,
            ]);

            $end = $start->copy()->addHours($this->rules->slotHours($tonnageNorm));

            try {
                $eventId = $this->calendar->createEvent(
                    title: "AC Installation ({$tonnageNorm}) - {$name}",
                    description: "Customer: {$name}\nPhone: {$phoneNorm}\nAddress: {$address}\nTonnage: {$tonnageNorm}\nAppointment #{$appointment->id} (via {$source})",
                    start: $start,
                    end: $end,
                );
            } catch (CalendarException $e) {
                $appointment->update(['status' => Appointment::STATUS_FAILED]);
                Log::error('book_appointment event creation failed', ['appointment' => $appointment->id, 'error' => $e->getMessage()]);

                return [
                    'status' => 'failed',
                    'booked' => false,
                    'appointment_id' => $appointment->id,
                    'reason' => 'The calendar event could not be created, so the booking is NOT confirmed. Offer a callback (request_callback).',
                ];
            }

            $appointment->update([
                'google_event_id' => $eventId,
                'status' => Appointment::STATUS_CONFIRMED,
            ]);

            return $this->confirmedResult($appointment, $start, $tonnageNorm);
        } finally {
            $lock->release();
        }
    }

    /**
     * request_callback(name, phone, message) - human handover.
     *
     * @return array<string, mixed>
     */
    public function requestCallback(string $name, string $phone, string $message): array
    {
        $name = trim(strip_tags($name));
        $message = trim(strip_tags($message));
        $phoneNorm = BusinessRules::normalizePhone($phone);

        if ($phoneNorm === null) {
            return ['saved' => false, 'errors' => ['phone' => 'A valid Pakistani phone number is required, e.g. 03001234567.']];
        }
        if ($name === '') {
            return ['saved' => false, 'errors' => ['name' => 'Name is required.']];
        }

        $callback = Callback::create([
            'name' => mb_substr($name, 0, 100),
            'phone' => $phoneNorm,
            'message' => mb_substr($message !== '' ? $message : '(no message)', 0, 2000),
        ]);

        $this->notifyStaff($callback);

        return [
            'saved' => true,
            'callback_id' => $callback->id,
            'note' => 'Saved for the team. Tell the customer our team will call them back; do not promise an exact time.',
        ];
    }

    private function isFree(CarbonInterface $start, ?string $tonnage): bool
    {
        $end = Carbon::instance($start)->addHours($this->rules->slotHours($tonnage));

        return $this->calendar->busyIntervals($start, $end) === [];
    }

    /**
     * Up to 4 free start times: the requested day first, then the next working days.
     *
     * @return list<array{date: string, day: string, time: string, time_12h: string}>
     */
    private function safeAlternatives(CarbonInterface $around, ?string $tonnage): array
    {
        try {
            return $this->alternatives($around, $tonnage);
        } catch (CalendarException) {
            return [];
        }
    }

    private function alternatives(CarbonInterface $around, ?string $tonnage): array
    {
        $hours = $this->rules->slotHours($tonnage);
        $now = $this->rules->now();
        $day = Carbon::instance($around)->startOfDay();
        if ($day->lessThan($now->copy()->startOfDay())) {
            $day = $now->copy()->startOfDay();
        }

        $found = [];
        for ($i = 0; $i < 7 && count($found) < 4; $i++, $day->addDay()) {
            if (! in_array($day->dayOfWeekIso, $this->rules->workingDays(), true)) {
                continue;
            }
            $open = $this->rules->openingOn($day);
            $latest = $this->rules->closingOn($day)->subHours($hours);
            $busy = $this->calendar->busyIntervals($open, $this->rules->closingOn($day));

            for ($t = $open->copy(); $t->lessThanOrEqualTo($latest) && count($found) < 4; $t->addHour()) {
                if ($t->lessThanOrEqualTo($now)) {
                    continue;
                }
                $end = $t->copy()->addHours($hours);
                $clash = false;
                foreach ($busy as [$bs, $be]) {
                    if ($bs < $end && $be > $t) {
                        $clash = true;
                        break;
                    }
                }
                if (! $clash) {
                    $found[] = [
                        'date' => $t->format('Y-m-d'),
                        'day' => $t->format('l'),
                        'time' => $t->format('H:i'),
                        'time_12h' => $t->format('g:i A'),
                    ];
                }
            }
        }

        return $found;
    }

    private function confirmedResult(Appointment $a, CarbonInterface $start, string $tonnage, bool $alreadyBooked = false): array
    {
        return [
            'status' => 'confirmed',
            'booked' => true,
            'already_booked' => $alreadyBooked,
            'appointment_id' => $a->id,
            'google_event_id' => $a->google_event_id,
            'name' => $a->name,
            'phone' => $a->phone,
            'address' => $a->address,
            'tonnage' => $tonnage,
            'date' => $start->format('Y-m-d'),
            'day' => $start->format('l'),
            'time' => $start->format('H:i'),
            'time_12h' => $start->format('g:i A'),
        ];
    }

    private function notifyStaff(Callback $callback): void
    {
        Log::channel('handover')->info('Callback requested', $callback->only(['id', 'name', 'phone', 'message']));

        $url = config('assistant.handover_webhook_url');
        if (! $url) {
            return;
        }
        try {
            Http::timeout(5)->post($url, [
                'text' => "📞 Callback request #{$callback->id}\nName: {$callback->name}\nPhone: {$callback->phone}\nMessage: {$callback->message}",
            ]);
        } catch (Throwable $e) {
            Log::warning('Handover webhook failed', ['error' => $e->getMessage()]);
        }
    }
}
