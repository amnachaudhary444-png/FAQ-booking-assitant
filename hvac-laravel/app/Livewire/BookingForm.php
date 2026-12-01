<?php

namespace App\Livewire;

use App\Services\Booking\BookingService;
use App\Services\Booking\BusinessRules;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * Plain booking form (no AI). Uses the same BookingService as the chat tools:
 * the slot is checked, then confirmed only when the Google Calendar event is created.
 */
class BookingForm extends Component
{
    #[Validate('required|string|min:2|max:100')]
    public string $name = '';

    #[Validate('required|string|max:20')]
    public string $phone = '';

    #[Validate('required|string|min:5|max:500')]
    public string $address = '';

    #[Validate('required|in:1 Ton,1.5 Ton')]
    public string $tonnage = '1 Ton';

    #[Validate('required|date_format:Y-m-d')]
    public string $date = '';

    #[Validate('required|date_format:H:i')]
    public string $time = '';

    /** Result of the last availability check, shown under the form. */
    public ?array $availability = null;

    /** Set when the booking is confirmed. */
    public ?array $confirmed = null;

    public ?string $error = null;

    public function mount(BusinessRules $rules): void
    {
        $this->date = $rules->now()->addDay()->format('Y-m-d');
        $this->time = '10:00';
    }

    public function checkSlot(BookingService $booking): void
    {
        $this->resetMessages();
        $this->validateOnly('tonnage');
        $this->validateOnly('date');
        $this->validateOnly('time');

        $this->availability = $booking->checkAvailability($this->date, $this->time, $this->tonnage);
    }

    public function pickAlternative(string $date, string $time, BookingService $booking): void
    {
        $this->date = $date;
        $this->time = $time;
        $this->checkSlot($booking);
    }

    public function book(BookingService $booking): void
    {
        $this->resetMessages();
        $this->validate();

        if (BusinessRules::normalizePhone($this->phone) === null) {
            $this->addError('phone', 'Enter a valid Pakistani phone number, e.g. 03001234567.');

            return;
        }

        $key = 'booking-form:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->error = 'Too many attempts. Please wait a minute.';

            return;
        }
        RateLimiter::hit($key, 60);

        $result = $booking->book($this->name, $this->phone, $this->address, $this->tonnage, $this->date, $this->time, 'form');

        if ($result['status'] === 'confirmed') {
            $this->confirmed = $result;
            $this->reset('name', 'phone', 'address');

            return;
        }

        if ($result['status'] === 'invalid') {
            foreach ($result['errors'] as $field => $message) {
                $this->addError($field, $message);
            }

            return;
        }

        $this->availability = ['available' => false] + $result;
        $this->error = $result['reason'] ?? 'The booking could not be completed. Please try again or request a callback in the chat.';
    }

    private function resetMessages(): void
    {
        $this->availability = null;
        $this->confirmed = null;
        $this->error = null;
        $this->resetErrorBag();
    }

    public function render()
    {
        return view('livewire.booking-form', ['tonnages' => BusinessRules::TONNAGES]);
    }
}
