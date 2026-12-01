<?php

namespace App\Services\Assistant;

use App\Services\Booking\BookingService;
use App\Services\Booking\BusinessRules;

/**
 * Tool definitions sent to Claude, and their execution.
 *
 * Guards enforced here (not only in the prompt):
 *  - book_appointment is refused unless check_availability reported that
 *    exact date/time free earlier in this conversation.
 *  - book_appointment reports "confirmed" only when the Google Calendar
 *    event was created (BookingService).
 */
class AssistantTools
{
    public function __construct(private readonly BookingService $booking) {}

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $tonnage = ['type' => 'string', 'enum' => BusinessRules::TONNAGES];

        return [
            [
                'type' => 'custom',
                'name' => 'check_availability',
                'description' => 'Check the company Google Calendar to see whether an installation can start at this date and time. '
                    .'Also checks working days, opening hours and that the job finishes before closing. '
                    .'Returns available true/false, and when not available, a reason and alternative free start times. '
                    .'Call this before telling the customer any time is free, and before book_appointment.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string', 'description' => 'Date as YYYY-MM-DD, e.g. 2026-12-03.'],
                        'time' => ['type' => 'string', 'description' => 'Start time, 24-hour HH:MM, e.g. 15:00 for 3 PM.'],
                        'tonnage' => $tonnage + ['description' => 'AC tonnage if known; it decides how long the slot must be.'],
                    ],
                    'required' => ['date', 'time'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'type' => 'custom',
                'name' => 'book_appointment',
                'description' => 'Book an AC installation: creates the Google Calendar event and saves the appointment. '
                    .'Only call after check_availability said this exact date and time is available AND the customer confirmed the summary. '
                    .'The booking is confirmed only if the result has status "confirmed".',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Customer full name.'],
                        'phone' => ['type' => 'string', 'description' => 'Customer phone number, e.g. 03001234567.'],
                        'address' => ['type' => 'string', 'description' => 'Full installation address in Okara.'],
                        'tonnage' => $tonnage,
                        'date' => ['type' => 'string', 'description' => 'Date as YYYY-MM-DD.'],
                        'time' => ['type' => 'string', 'description' => 'Start time, 24-hour HH:MM.'],
                    ],
                    'required' => ['name', 'phone', 'address', 'tonnage', 'date', 'time'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'type' => 'custom',
                'name' => 'request_callback',
                'description' => 'Hand the customer over to a human: saves a callback request for the team. '
                    .'Use when the answer is not in the database, the customer wants a person or is unhappy, '
                    .'wants to change/cancel a booking, or a booking failed.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Customer name.'],
                        'phone' => ['type' => 'string', 'description' => 'Customer phone number, e.g. 03001234567.'],
                        'message' => ['type' => 'string', 'description' => 'One line: what the customer needs, in English.'],
                    ],
                    'required' => ['name', 'phone', 'message'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{result: array<string, mixed>, is_error: bool}
     */
    public function execute(string $name, array $input, ConversationState $state): array
    {
        $str = fn (string $k) => isset($input[$k]) && is_scalar($input[$k]) ? trim((string) $input[$k]) : '';

        switch ($name) {
            case 'check_availability':
                $tonnage = $str('tonnage') !== '' ? $str('tonnage') : null;
                $result = $this->booking->checkAvailability($str('date'), $str('time'), $tonnage);
                if (($result['available'] ?? false) === true) {
                    $state->checkedSlots[ConversationState::slotKey($result['date'], $result['time'], $result['tonnage'])] = true;
                }

                return ['result' => $result, 'is_error' => false];

            case 'book_appointment':
                $start = $this->booking->rules()->parseStart($str('date'), $str('time'));
                $tonnage = BusinessRules::normalizeTonnage($str('tonnage'));
                if ($start === null || $tonnage === null) {
                    return ['result' => ['status' => 'invalid', 'booked' => false, 'reason' => 'Use date YYYY-MM-DD, time HH:MM and tonnage "1 Ton" or "1.5 Ton".'], 'is_error' => true];
                }
                $d = $start->format('Y-m-d');
                $t = $start->format('H:i');
                $checked = isset($state->checkedSlots[ConversationState::slotKey($d, $t, $tonnage)])
                    || isset($state->checkedSlots[ConversationState::slotKey($d, $t, null)]);
                if (! $checked) {
                    return ['result' => [
                        'status' => 'not_checked',
                        'booked' => false,
                        'reason' => "Call check_availability for {$d} {$t} ({$tonnage}) first and confirm with the customer.",
                    ], 'is_error' => true];
                }

                $result = $this->booking->book(
                    $str('name'), $str('phone'), $str('address'), $tonnage, $d, $t, 'chat'
                );
                if (($result['status'] ?? null) === 'confirmed') {
                    $state->confirmedAppointments[] = $result['appointment_id'];
                }

                return ['result' => $result, 'is_error' => false];

            case 'request_callback':
                return ['result' => $this->booking->requestCallback($str('name'), $str('phone'), $str('message')), 'is_error' => false];

            default:
                return ['result' => ['error' => "Unknown tool {$name}."], 'is_error' => true];
        }
    }
}
