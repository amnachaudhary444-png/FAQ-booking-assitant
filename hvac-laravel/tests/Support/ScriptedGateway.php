<?php

namespace Tests\Support;

use App\Services\Assistant\ModelGateway;

/**
 * Plays back pre-written model responses and records every request.
 * Each step is either a response array or a closure(messages) => response.
 */
class ScriptedGateway implements ModelGateway
{
    /** @var list<array{system: string, messages: array, tools: array}> */
    public array $requests = [];

    public function __construct(private array $steps) {}

    public static function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    public static function tool(string $name, array $input, ?string $id = null, string $preface = ''): array
    {
        $content = [];
        if ($preface !== '') {
            $content[] = ['type' => 'text', 'text' => $preface];
        }
        $content[] = ['type' => 'tool_use', 'id' => $id ?? 'toolu_'.$name.'_'.substr(md5(json_encode($input)), 0, 6), 'name' => $name, 'input' => $input];

        return ['stop_reason' => 'tool_use', 'content' => $content];
    }

    public function send(string $system, array $messages, array $tools): array
    {
        $this->requests[] = compact('system', 'messages', 'tools');
        if ($this->steps === []) {
            throw new \RuntimeException('ScriptedGateway ran out of steps.');
        }
        $step = array_shift($this->steps);

        return $step instanceof \Closure ? $step($messages) : $step;
    }

    /** The tool_result payloads in the last request, decoded. */
    public function lastToolResults(): array
    {
        $last = end($this->requests)['messages'];
        $msg = end($last);

        return array_map(fn ($r) => json_decode($r['content'], true), $msg['content']);
    }
}
