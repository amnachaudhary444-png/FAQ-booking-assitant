<?php

namespace App\Services\Assistant;

use Anthropic\Client;

class AnthropicGateway implements ModelGateway
{
    public function __construct(private readonly Client $client) {}

    public function send(string $system, array $messages, array $tools): array
    {
        $response = $this->client->beta->messages->create(
            model: config('assistant.model'),
            maxTokens: config('assistant.max_tokens'),
            system: [
                ['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']],
            ],
            messages: $messages,
            tools: $tools,
            // Thinking is adaptive by default on this model; effort keeps chat replies quick.
            outputConfig: ['effort' => config('assistant.effort')],
            // Cache the growing conversation as well as the system prompt.
            cacheControl: ['type' => 'ephemeral'],
            // If a safety classifier declines, the API retries on its default fallback model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        // Back to plain wire-format arrays so the history can live in the session.
        $content = json_decode(json_encode($response->content), true) ?? [];
        foreach ($content as &$block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? []) === []) {
                $block['input'] = new \stdClass; // keep {} rather than []
            }
        }
        unset($block);

        return [
            'stop_reason' => $response->stopReason,
            'content' => $content,
        ];
    }
}
