<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ConversationState;
use App\Services\Assistant\ModelGateway;
use App\Services\Assistant\SystemPromptBuilder;
use Tests\Support\ScriptedGateway;
use Tests\TestCase;

class ChatAssistantTest extends TestCase
{
    private function assistantWith(array $steps): array
    {
        $gateway = new ScriptedGateway($steps);
        $this->app->instance(ModelGateway::class, $gateway);

        return [app(ChatAssistant::class), $gateway];
    }

    private const DETAILS = [
        'name' => 'Ali Khan', 'phone' => '03001234567', 'address' => 'House 12, Street 4, Okara',
        'tonnage' => '1.5 Ton', 'date' => '2026-12-02', 'time' => '10:00',
    ];

    public function test_system_prompt_is_built_from_the_database(): void
    {
        $prompt = app(SystemPromptBuilder::class)->build();

        $this->assertStringContainsString('Rule: Use the tool, never guess.', $prompt);
        $this->assertStringContainsString('If the user writes in Roman Urdu, reply in Roman Urdu.', $prompt);
        $this->assertStringContainsString("Q: What is the installation warranty?\nA: 30 days installation warranty", $prompt);
        $this->assertStringContainsString('15_ton_charge: 2000', $prompt);
        $this->assertStringContainsString('working_days: Monday to Saturday', $prompt);
        // Byte-stable between calls (prompt cache).
        $this->assertSame($prompt, app(SystemPromptBuilder::class)->build());
    }

    public function test_sends_tools_and_todays_date_as_a_system_message(): void
    {
        [$assistant, $gateway] = $this->assistantWith([ScriptedGateway::text('Rs. 2000.')]);

        $reply = $assistant->reply(new ConversationState, '1 ton ki installation kitne ki hai?');

        $this->assertSame('Rs. 2000.', $reply->text);
        $this->assertSame([], $reply->auditFlags);
        $req = $gateway->requests[0];
        $this->assertSame(['check_availability', 'book_appointment', 'request_callback'], array_column($req['tools'], 'name'));
        $this->assertSame('user', $req['messages'][0]['role']);
        $this->assertSame('system', $req['messages'][1]['role']);
        $this->assertStringContainsString('Tuesday, 2026-12-01 10:00 AM', $req['messages'][1]['content']);
        $this->assertStringContainsString('Tomorrow is Wednesday, 2026-12-02', $req['messages'][1]['content']);
    }

    public function test_full_booking_flow_creates_a_calendar_event(): void
    {
        [$assistant, $gateway] = $this->assistantWith([
            ScriptedGateway::tool('check_availability', ['date' => '2026-12-02', 'time' => '10:00', 'tonnage' => '1.5 Ton']),
            ScriptedGateway::text('Kal 10 baje slot available hai. Confirm karein?'),
            ScriptedGateway::tool('book_appointment', self::DETAILS),
            ScriptedGateway::text('Aap ki booking confirm ho gayi hai: Wednesday 2 Dec, 10:00 AM, 1.5 Ton.'),
        ]);
        $state = new ConversationState;

        $first = $assistant->reply($state, 'Kal 10 baje 1.5 ton lagwana hai');
        $this->assertTrue($first->toolCalls[0]['result']['available']);

        $second = $assistant->reply($state, 'haan confirm');
        $this->assertSame('confirmed', $second->toolCalls[0]['result']['status']);
        $this->assertSame([], $second->auditFlags);
        $this->assertSame(1, Appointment::where('status', 'confirmed')->count());
        $this->assertCount(1, $this->calendar->events());

        // History keeps the assistant tool_use, then a single user message with the result.
        $toolResultMsg = $gateway->requests[3]['messages'][count($gateway->requests[3]['messages']) - 1];
        $this->assertSame('tool_result', $toolResultMsg['content'][0]['type']);
    }

    public function test_booking_without_availability_check_is_refused(): void
    {
        [$assistant, $gateway] = $this->assistantWith([
            ScriptedGateway::tool('book_appointment', self::DETAILS),
            ScriptedGateway::text('Let me check the time first.'),
        ]);

        $reply = $assistant->reply(new ConversationState, 'Book me tomorrow 10am, 1.5 ton, Ali Khan 03001234567, House 12 Okara');

        $this->assertSame('not_checked', $reply->toolCalls[0]['result']['status']);
        $this->assertSame(0, Appointment::count());
        $this->assertSame([], $this->calendar->events());
        $this->assertTrue($gateway->requests[1]['messages'][3]['content'][0]['isError']);
    }

    public function test_check_for_one_ton_does_not_allow_booking_one_and_a_half_ton(): void
    {
        [$assistant] = $this->assistantWith([
            ScriptedGateway::tool('check_availability', ['date' => '2026-12-02', 'time' => '17:00', 'tonnage' => '1 Ton']),
            ScriptedGateway::tool('book_appointment', ['tonnage' => '1.5 Ton', 'time' => '17:00'] + self::DETAILS),
            ScriptedGateway::text('...'),
        ]);

        $reply = $assistant->reply(new ConversationState, 'x');

        $this->assertTrue($reply->toolCalls[0]['result']['available']);
        $this->assertSame('not_checked', $reply->toolCalls[1]['result']['status']);
    }

    public function test_calendar_outage_is_reported_not_booked(): void
    {
        $this->calendar->failOnCreate = true;
        [$assistant] = $this->assistantWith([
            ScriptedGateway::tool('check_availability', ['date' => '2026-12-02', 'time' => '10:00', 'tonnage' => '1.5 Ton']),
            ScriptedGateway::tool('book_appointment', self::DETAILS),
            ScriptedGateway::text('Sorry, booking confirm nahi ho saki. Hum aap ko call karenge.'),
        ]);

        $reply = $assistant->reply(new ConversationState, 'confirm');

        $this->assertSame('failed', $reply->toolCalls[1]['result']['status']);
        $this->assertSame([], $reply->auditFlags); // negated claim is not flagged
        $this->assertSame(0, Appointment::where('status', 'confirmed')->count());
    }

    public function test_audit_flags_invented_price_warranty_and_fake_booking(): void
    {
        [$assistant] = $this->assistantWith([
            ScriptedGateway::text('Gas refill Rs. 3500 hai aur 1 year warranty hai. Your booking is confirmed!'),
        ]);

        $reply = $assistant->reply(new ConversationState, 'gas refill?');

        $this->assertContains('unknown_price:3500', $reply->auditFlags);
        $this->assertContains('unknown_warranty:1', $reply->auditFlags);
        $this->assertContains('booking_claim_without_confirmation', $reply->auditFlags);
    }

    public function test_callback_handover(): void
    {
        [$assistant] = $this->assistantWith([
            ScriptedGateway::tool('request_callback', ['name' => 'Bilal', 'phone' => '03217654321', 'message' => 'Wants gas refill price']),
            ScriptedGateway::text('We will confirm and call you back.'),
        ]);

        $reply = $assistant->reply(new ConversationState, 'gas refill price? Bilal 03217654321');

        $this->assertTrue($reply->calledTool('request_callback'));
        $this->assertDatabaseHas('callbacks', ['name' => 'Bilal', 'phone' => '03217654321']);
    }

    public function test_refusal_and_api_errors_roll_back_the_turn(): void
    {
        [$assistant] = $this->assistantWith([
            ['stop_reason' => 'refusal', 'content' => []],
            fn () => throw new \RuntimeException('API down'),
        ]);
        $state = new ConversationState;

        $r1 = $assistant->reply($state, 'something odd');
        $this->assertTrue($r1->error);
        $this->assertSame([], $state->messages);

        $r2 = $assistant->reply($state, 'hello');
        $this->assertTrue($r2->error);
        $this->assertStringContainsString('something went wrong', $r2->text);
        $this->assertSame([], $state->messages);
    }

    public function test_tool_loop_is_capped(): void
    {
        $steps = array_fill(0, 10, ScriptedGateway::tool('check_availability', ['date' => '2026-12-02', 'time' => '10:00']));
        [$assistant, $gateway] = $this->assistantWith($steps);

        $reply = $assistant->reply(new ConversationState, 'loop');

        $this->assertCount(config('assistant.max_tool_rounds'), $gateway->requests);
        $this->assertStringContainsString('our team will call you back', $reply->text);
    }
}
