<?php

namespace Tests\Feature;

use App\Livewire\BookingForm;
use App\Livewire\ChatWidget;
use App\Livewire\FaqList;
use App\Models\Appointment;
use App\Services\Assistant\ModelGateway;
use Livewire\Livewire;
use Tests\Support\ScriptedGateway;
use Tests\TestCase;

class LivewireComponentsTest extends TestCase
{
    public function test_home_page_shows_policies_from_the_database(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('AC Installation Okara')
            ->assertSee('Rs. 2,000')
            ->assertSee('Monday to Saturday, 9:00 AM to 8:00 PM')
            ->assertSee('30 days installation warranty')
            ->assertSeeLivewire(FaqList::class)
            ->assertSeeLivewire(BookingForm::class)
            ->assertSeeLivewire(ChatWidget::class);
    }

    public function test_faq_list_shows_and_filters_faqs(): void
    {
        Livewire::test(FaqList::class)
            ->assertSee('What are 1 ton AC installation charges?')
            ->assertSee('No, piping and stand are charged separately if needed')
            ->set('search', 'warranty')
            ->assertSee('30 days installation warranty')
            ->assertDontSee('Do you install old ACs?');
    }

    public function test_booking_form_checks_and_books(): void
    {
        Livewire::test(BookingForm::class)
            ->assertSet('date', '2026-12-02')
            ->set('tonnage', '1.5 Ton')
            ->set('time', '10:00')
            ->call('checkSlot')
            ->assertSee('is available')
            ->set('name', 'Sara Ahmed')
            ->set('phone', '03111234567')
            ->set('address', 'Mohalla Islamabad, Okara')
            ->call('book')
            ->assertHasNoErrors()
            ->assertSee('Booking confirmed');

        $this->assertSame('form', Appointment::first()->source);
        $this->assertCount(1, $this->calendar->events());
    }

    public function test_booking_form_has_tonnage_dropdown_and_validates(): void
    {
        Livewire::test(BookingForm::class)
            ->assertSeeHtml('<option value="1 Ton">1 Ton</option>')
            ->assertSeeHtml('<option value="1.5 Ton">1.5 Ton</option>')
            ->set('tonnage', '2 Ton')
            ->set('phone', 'abc')
            ->call('book')
            ->assertHasErrors(['tonnage', 'name', 'address']);
    }

    public function test_booking_form_does_not_confirm_when_calendar_fails(): void
    {
        $this->calendar->failOnCreate = true;

        Livewire::test(BookingForm::class)
            ->set(['name' => 'Sara Ahmed', 'phone' => '03111234567', 'address' => 'Mohalla Islamabad, Okara', 'time' => '10:00'])
            ->call('book')
            ->assertDontSee('Booking confirmed')
            ->assertSee('NOT confirmed');

        $this->assertSame(0, Appointment::where('status', 'confirmed')->count());
    }

    public function test_booking_form_offers_alternatives_for_a_taken_slot(): void
    {
        $this->calendar->block($this->at('2026-12-02 09:00'), $this->at('2026-12-02 13:00'));

        Livewire::test(BookingForm::class)
            ->set('time', '10:00')
            ->call('checkSlot')
            ->assertSee('already booked')
            ->assertSee('1:00 PM')
            ->call('pickAlternative', '2026-12-02', '13:00')
            ->assertSet('time', '13:00')
            ->assertSee('is available');
    }

    public function test_chat_widget_sends_messages_through_the_assistant(): void
    {
        $this->app->instance(ModelGateway::class, new ScriptedGateway([
            ScriptedGateway::text('1 ton installation charges Rs. 2000 hain.'),
        ]));

        Livewire::test(ChatWidget::class)
            ->call('toggle')
            ->assertSee('Talk to a person')
            ->set('input', '1 ton installation charges?')
            ->call('send')
            ->assertSet('input', '')
            ->assertSee('1 ton installation charges?')
            ->assertSee('1 ton installation charges Rs. 2000 hain.');
    }
}
