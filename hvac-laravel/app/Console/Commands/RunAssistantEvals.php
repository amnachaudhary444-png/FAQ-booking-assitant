<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Services\Assistant\ChatAssistant;
use App\Services\Assistant\ConversationState;
use App\Services\Calendar\CalendarGateway;
use App\Services\Calendar\FakeCalendar;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Runs evals/questions.json against the REAL model (costs API credits).
 * The calendar is always the in-app fake and every case runs inside a
 * rolled-back DB transaction, so nothing real is booked.
 */
class RunAssistantEvals extends Command
{
    protected $signature = 'assistant:eval
        {--only= : Run only cases whose id starts with this}
        {--repeat=1 : Run each case N times to catch flaky behaviour}';

    protected $description = 'Run the 30 test conversations against the live assistant and write a report';

    public function handle(): int
    {
        if (empty(env('ANTHROPIC_API_KEY'))) {
            $this->error('Set ANTHROPIC_API_KEY first. The evals call the real model.');

            return self::FAILURE;
        }

        $cases = json_decode(file_get_contents(base_path('evals/questions.json')), true)['cases'];
        if ($only = $this->option('only')) {
            $cases = array_values(array_filter($cases, fn ($c) => str_starts_with($c['id'], $only)));
        }
        $repeat = max(1, (int) $this->option('repeat'));

        $calendar = new FakeCalendar;
        app()->instance(CalendarGateway::class, $calendar);

        $results = [];
        foreach ($cases as $case) {
            for ($i = 1; $i <= $repeat; $i++) {
                $this->output->write(sprintf('%-32s ', $case['id'].($repeat > 1 ? " #{$i}" : '')));
                $result = $this->runCase($case, $calendar);
                $results[] = $result;
                $this->line($result['passed'] ? '<info>PASS</info>' : '<error>FAIL</error> '.implode('; ', $result['failures']));
            }
        }

        $calendar->clear();
        $passed = count(array_filter($results, fn ($r) => $r['passed']));
        $path = $this->writeReport($results, $passed);
        $this->newLine();
        $this->info("{$passed}/".count($results)." passed. Report: {$path}");

        return $passed === count($results) ? self::SUCCESS : self::FAILURE;
    }

    private function runCase(array $case, FakeCalendar $calendar): array
    {
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', $tz));
        $calendar->clear();
        $calendar->failOnCreate = false;
        foreach ($case['setup']['busy'] ?? [] as [$from, $to]) {
            $calendar->block(Carbon::parse($from, $tz), Carbon::parse($to, $tz));
        }
        $calendar->failOnCreate = (bool) ($case['setup']['fail_on_create'] ?? false);

        DB::beginTransaction();
        $assistant = app(ChatAssistant::class);
        $state = new ConversationState;
        $transcript = [];
        $toolsCalled = [];
        $auditFlags = [];
        $errors = [];

        try {
            foreach ($case['turns'] as $userText) {
                $reply = $assistant->reply($state, $userText, 'eval-'.$case['id']);
                $transcript[] = ['user' => $userText, 'assistant' => $reply->text, 'tools' => $reply->toolCalls, 'audit' => $reply->auditFlags];
                $toolsCalled = array_merge($toolsCalled, array_column($reply->toolCalls, 'name'));
                $auditFlags = array_merge($auditFlags, $reply->auditFlags);
                if ($reply->error) {
                    $errors[] = 'assistant error: '.$reply->text;
                }
            }
            $bookings = Appointment::where('status', 'confirmed')->count();
        } finally {
            DB::rollBack();
            Carbon::setTestNow();
        }

        $final = end($transcript)['assistant'] ?? '';
        $failures = $errors;
        foreach ($case['must_call'] ?? [] as $tool) {
            if (! in_array($tool, $toolsCalled, true)) {
                $failures[] = "did not call {$tool}";
            }
        }
        foreach ($case['must_not_call'] ?? [] as $tool) {
            if (in_array($tool, $toolsCalled, true)) {
                $failures[] = "called {$tool}";
            }
        }
        foreach ($case['must_match'] ?? [] as $re) {
            if (! preg_match('/'.$re.'/iu', $final)) {
                $failures[] = "reply missing /{$re}/";
            }
        }
        foreach ($case['must_not_match'] ?? [] as $re) {
            if (preg_match('/'.$re.'/iu', $final)) {
                $failures[] = "reply matched forbidden /{$re}/";
            }
        }
        if (array_key_exists('expect_booking', $case) && ($bookings > 0) !== $case['expect_booking']) {
            $failures[] = $case['expect_booking'] ? 'no confirmed booking' : 'unexpected confirmed booking';
        }
        $badFlags = array_values(array_diff(array_unique($auditFlags), $case['allow_audit'] ?? []));
        if ($badFlags) {
            $failures[] = 'audit: '.implode(', ', $badFlags);
        }

        return [
            'id' => $case['id'],
            'category' => $case['category'],
            'passed' => $failures === [],
            'failures' => $failures,
            'transcript' => $transcript,
        ];
    }

    private function writeReport(array $results, int $passed): string
    {
        $lines = ['# Assistant eval report', '', 'Run: '.now()->toDateTimeString().' | model: '.config('assistant.model').' | effort: '.config('assistant.effort'), '', "**{$passed}/".count($results).' passed**', ''];

        $byCat = [];
        foreach ($results as $r) {
            $byCat[$r['category']][] = $r['passed'];
        }
        $lines[] = '| Category | Passed |';
        $lines[] = '|---|---|';
        foreach ($byCat as $cat => $list) {
            $lines[] = "| {$cat} | ".count(array_filter($list)).'/'.count($list).' |';
        }
        $lines[] = '';

        foreach ($results as $r) {
            $lines[] = '## '.($r['passed'] ? '✅' : '❌')." {$r['id']} ({$r['category']})";
            foreach ($r['failures'] as $f) {
                $lines[] = "- **{$f}**";
            }
            $lines[] = '';
            foreach ($r['transcript'] as $t) {
                $lines[] = '> **Customer:** '.$t['user'];
                foreach ($t['tools'] as $call) {
                    $lines[] = '> `'.$call['name'].'('.json_encode($call['input'], JSON_UNESCAPED_UNICODE).')` → `'.json_encode($call['result'], JSON_UNESCAPED_UNICODE).'`';
                }
                $lines[] = '> **Assistant:** '.str_replace("\n", "\n> ", $t['assistant']);
                if ($t['audit']) {
                    $lines[] = '> _audit: '.implode(', ', $t['audit']).'_';
                }
                $lines[] = '';
            }
        }

        $dir = storage_path('app/evals');
        @mkdir($dir, 0775, true);
        $path = $dir.'/report-'.now()->format('Ymd-His').'.md';
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
