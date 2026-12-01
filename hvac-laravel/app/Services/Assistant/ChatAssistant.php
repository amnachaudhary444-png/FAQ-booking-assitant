<?php

namespace App\Services\Assistant;

use App\Services\Booking\BusinessRules;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The tool loop: visitor message in, reply text out.
 * Claude decides which tools to call; AssistantTools runs them on this server.
 */
class ChatAssistant
{
    public const MAX_USER_TURNS = 40;

    public function __construct(
        private readonly ModelGateway $model,
        private readonly AssistantTools $tools,
        private readonly SystemPromptBuilder $prompt,
        private readonly ReplyAuditor $auditor,
        private readonly BusinessRules $rules,
    ) {}

    public function reply(ConversationState $state, string $userText, string $conversationId = ''): AssistantReply
    {
        $userText = trim(mb_substr($userText, 0, 1000));
        if ($userText === '') {
            return new AssistantReply('');
        }
        if ($state->userTurns >= self::MAX_USER_TURNS) {
            return new AssistantReply('This chat is getting long. Please refresh the page to start a new chat, or use the booking form.', error: true);
        }

        $snapshot = $state->toArray();
        $state->userTurns++;
        $state->messages[] = ['role' => 'user', 'content' => $userText];
        // Today's date as a mid-conversation system message: the cached
        // system prompt stays byte-identical, and "kal"/"tomorrow" resolve correctly.
        $state->messages[] = ['role' => 'system', 'content' => $this->clockNote()];

        $system = $this->prompt->build();
        $toolDefs = $this->tools->definitions();
        $toolCalls = [];
        $text = '';

        try {
            for ($round = 0; $round < config('assistant.max_tool_rounds'); $round++) {
                $response = $this->model->send($system, $state->messages, $toolDefs);
                $stop = $response['stop_reason'];

                if ($stop === 'refusal' || $stop === 'max_tokens') {
                    $this->restore($state, $snapshot);
                    Log::channel('chat')->warning('Model stopped', ['conversation' => $conversationId, 'stop_reason' => $stop]);

                    return new AssistantReply(
                        "Sorry, I can't help with that here. For AC installation questions or bookings I'm happy to help, or leave your name and number and our team will call you.",
                        $toolCalls,
                        error: true,
                    );
                }

                $state->messages[] = ['role' => 'assistant', 'content' => $response['content']];

                $toolUses = array_values(array_filter($response['content'], fn ($b) => ($b['type'] ?? null) === 'tool_use'));
                if ($stop !== 'tool_use' || $toolUses === []) {
                    $text = $this->textOf($response['content']);
                    break;
                }

                $results = [];
                foreach ($toolUses as $use) {
                    $input = (array) ($use['input'] ?? []);
                    $out = $this->tools->execute($use['name'], $input, $state);
                    $toolCalls[] = ['name' => $use['name'], 'input' => $input, 'result' => $out['result']];
                    $results[] = [
                        'type' => 'tool_result',
                        'toolUseID' => $use['id'],
                        'content' => json_encode($out['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'isError' => $out['is_error'],
                    ];
                }
                // All results for one assistant turn go back in a single user message.
                $state->messages[] = ['role' => 'user', 'content' => $results];
            }
        } catch (Throwable $e) {
            $this->restore($state, $snapshot);
            Log::channel('chat')->error('Assistant error', ['conversation' => $conversationId, 'error' => $e->getMessage()]);

            return new AssistantReply(
                'Sorry, something went wrong on our side. Please try again, or use the booking form on this page.',
                $toolCalls,
                error: true,
            );
        }

        if ($text === '') {
            // Tool loop hit the round limit without a final answer.
            $text = 'Sorry, I could not finish that. Please leave your name and phone number and our team will call you back.';
        }

        $flags = $this->auditor->audit($text, $state);

        Log::channel('chat')->info('turn', [
            'conversation' => $conversationId,
            'user' => $userText,
            'assistant' => $text,
            'tools' => array_map(fn ($c) => ['name' => $c['name'], 'input' => $c['input'], 'result' => $c['result']], $toolCalls),
            'audit' => $flags,
        ]);

        return new AssistantReply($text, $toolCalls, $flags);
    }

    private function clockNote(): string
    {
        $now = $this->rules->now();

        return sprintf(
            'Current date and time in Okara: %s, %s (%s). Tomorrow is %s, %s.',
            $now->format('l'),
            $now->format('Y-m-d g:i A'),
            $now->getTimezone()->getName(),
            $now->copy()->addDay()->format('l'),
            $now->copy()->addDay()->format('Y-m-d'),
        );
    }

    /** @param list<array<string, mixed>> $content */
    private function textOf(array $content): string
    {
        $parts = [];
        foreach ($content as $block) {
            if (($block['type'] ?? null) === 'text' && trim($block['text'] ?? '') !== '') {
                $parts[] = trim($block['text']);
            }
        }

        return implode("\n\n", $parts);
    }

    private function restore(ConversationState $state, array $snapshot): void
    {
        $restored = ConversationState::fromArray($snapshot);
        $state->messages = $restored->messages;
        $state->userTurns = $restored->userTurns;
        // checkedSlots / confirmedAppointments are kept: they record real calendar results.
    }
}
