<?php

namespace App\Livewire;

use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ConversationState;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Floating chat window. Only the display transcript lives in the component;
 * the Claude history and booking guards stay server-side in the session.
 */
class ChatWidget extends Component
{
    public bool $open = false;

    public string $input = '';

    /** @var list<array{role: string, text: string}> */
    public array $transcript = [];

    #[Locked]
    public string $conversationId = '';

    public function mount(): void
    {
        $this->conversationId = session('chat.current') ?? (string) Str::uuid();
        session(['chat.current' => $this->conversationId]);
        $this->transcript = session("chat.transcript.{$this->conversationId}", []);
    }

    public function toggle(): void
    {
        $this->open = ! $this->open;
    }

    public function send(ChatAssistant $assistant): void
    {
        $text = trim($this->input);
        $this->input = '';
        if ($text === '') {
            return;
        }

        $this->transcript[] = ['role' => 'user', 'text' => mb_substr($text, 0, 1000)];

        $key = 'chat:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, config('assistant.rate_limit_per_minute'))) {
            $this->transcript[] = ['role' => 'assistant', 'text' => 'You are sending messages too quickly. Please wait a minute.'];
            $this->persist();

            return;
        }
        RateLimiter::hit($key, 60);

        $state = ConversationState::fromArray(session("chat.state.{$this->conversationId}"));
        $reply = $assistant->reply($state, $text, $this->conversationId);
        session(["chat.state.{$this->conversationId}" => $state->toArray()]);

        $this->transcript[] = ['role' => 'assistant', 'text' => $reply->text];
        $this->persist();
    }

    /** "Talk to a person" button: ask the assistant to start a handover. */
    public function askForHuman(ChatAssistant $assistant): void
    {
        $this->input = 'I want to talk to a person. Please arrange a callback.';
        $this->send($assistant);
    }

    public function restart(): void
    {
        session()->forget(["chat.state.{$this->conversationId}", "chat.transcript.{$this->conversationId}"]);
        $this->conversationId = (string) Str::uuid();
        session(['chat.current' => $this->conversationId]);
        $this->transcript = [];
    }

    private function persist(): void
    {
        session(["chat.transcript.{$this->conversationId}" => $this->transcript]);
    }

    public function render()
    {
        return view('livewire.chat-widget');
    }
}
