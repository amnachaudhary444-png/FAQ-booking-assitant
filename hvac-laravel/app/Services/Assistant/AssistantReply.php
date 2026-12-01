<?php

namespace App\Services\Assistant;

class AssistantReply
{
    /**
     * @param  list<array{name: string, input: array<string, mixed>, result: array<string, mixed>}>  $toolCalls
     * @param  list<string>  $auditFlags
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls = [],
        public readonly array $auditFlags = [],
        public readonly bool $error = false,
    ) {}

    public function calledTool(string $name): bool
    {
        foreach ($this->toolCalls as $call) {
            if ($call['name'] === $name) {
                return true;
            }
        }

        return false;
    }
}
