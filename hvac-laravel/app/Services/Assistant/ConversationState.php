<?php

namespace App\Services\Assistant;

/**
 * One visitor's conversation: the Claude message history plus facts the
 * server tracks itself (which slots were checked, which bookings succeeded).
 * Stored server-side in the Laravel session, never sent to the browser.
 */
class ConversationState
{
    /** @var list<array<string, mixed>> Claude messages (wire format). */
    public array $messages = [];

    /** @var array<string, true> "Y-m-d|H:i|tonnage-or-*" slots that check_availability reported free. */
    public array $checkedSlots = [];

    /** @var list<int> appointment ids confirmed in this conversation. */
    public array $confirmedAppointments = [];

    public int $userTurns = 0;

    public static function fromArray(?array $data): self
    {
        $state = new self;
        if ($data) {
            $state->messages = $data['messages'] ?? [];
            $state->checkedSlots = $data['checkedSlots'] ?? [];
            $state->confirmedAppointments = $data['confirmedAppointments'] ?? [];
            $state->userTurns = $data['userTurns'] ?? 0;
        }

        return $state;
    }

    public function toArray(): array
    {
        return [
            'messages' => $this->messages,
            'checkedSlots' => $this->checkedSlots,
            'confirmedAppointments' => $this->confirmedAppointments,
            'userTurns' => $this->userTurns,
        ];
    }

    public static function slotKey(string $date, string $time, ?string $tonnage): string
    {
        return $date.'|'.$time.'|'.($tonnage ?? '*');
    }
}
