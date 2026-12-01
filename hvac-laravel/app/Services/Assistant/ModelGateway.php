<?php

namespace App\Services\Assistant;

/**
 * One Claude Messages API call. Swapped for a scripted fake in tests.
 */
interface ModelGateway
{
    /**
     * @param  string  $system  stable system prompt (cached)
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @return array{stop_reason: ?string, content: list<array<string, mixed>>}
     *                                                                          content blocks in API wire format
     */
    public function send(string $system, array $messages, array $tools): array;
}
