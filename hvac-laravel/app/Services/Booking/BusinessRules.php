<?php

namespace App\Services\Booking;

use App\Models\BusinessPolicy;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Booking rules read from the business_policies table.
 * Nothing here is hard-coded: change the table and the rules follow.
 */
class BusinessRules
{
    public const TONNAGES = ['1 Ton', '1.5 Ton'];

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** @var array<string, string> */
    private array $policies;

    public function __construct(?array $policies = null)
    {
        $this->policies = $policies ?? BusinessPolicy::map();
    }

    public function policy(string $key, ?string $default = null): ?string
    {
        return $this->policies[$key] ?? $default;
    }

    public function timezone(): string
    {
        return config('app.timezone');
    }

    public function now(): Carbon
    {
        return Carbon::now($this->timezone());
    }

    /** "1", "1 ton", "1.0 Ton" -> "1 Ton"; "1.5", "1.5ton", "dedh" -> "1.5 Ton"; else null. */
    public static function normalizeTonnage(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = strtolower(trim($value));
        $v = preg_replace('/\s+/', ' ', $v);
        if (preg_match('/^(1\.5|1,5|one and a half|dedh|derh|dairh)(\s*-?\s*tons?)?$/', $v)) {
            return '1.5 Ton';
        }
        if (preg_match('/^(1|1\.0|one|aik|ek)(\s*-?\s*tons?)?$/', $v)) {
            return '1 Ton';
        }

        return null;
    }

    /** Pakistani numbers -> 03XXXXXXXXX (mobile) or 0XXXXXXXXX(X) (landline); else null. */
    public static function normalizePhone(?string $value): ?string
    {
        $digits = preg_replace('/[\s\-().]/', '', (string) $value);
        if (preg_match('/^(?:\+92|0092|92|0)(3\d{9})$/', $digits, $m)) {
            return '0'.$m[1];
        }
        if (preg_match('/^(?:\+92|0092|92)?0?([1-9]\d{8,9})$/', $digits, $m) && ! str_starts_with($m[1], '3')) {
            return '0'.$m[1];
        }

        return null;
    }

    /** Hours the calendar is blocked for a job. Unknown tonnage -> the longest job. */
    public function slotHours(?string $tonnage): int
    {
        $one = (int) $this->policy('1_ton_slot_hours', '3');
        $oneFive = (int) $this->policy('15_ton_slot_hours', '4');

        return match ($tonnage) {
            '1 Ton' => $one,
            '1.5 Ton' => $oneFive,
            default => max($one, $oneFive),
        };
    }

    /** Parse Y-m-d + H:i in the business timezone, or null if malformed. */
    public function parseStart(string $date, string $time): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time)) {
            return null;
        }
        try {
            $start = Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $this->timezone());
        } catch (\Throwable) {
            return null;
        }
        // Reject overflow like 2026-02-31.
        if ($start === null || $start->format('Y-m-d') !== $date) {
            return null;
        }

        return $start->setSecond(0);
    }

    /** @return list<int> ISO day numbers (1 = Monday ... 7 = Sunday) the business works. */
    public function workingDays(): array
    {
        $text = strtolower((string) $this->policy('working_days', 'Monday to Saturday'));
        if (preg_match('/(\w+day)\s*(?:to|-|–)\s*(\w+day)/', $text, $m)) {
            $from = array_search($m[1], self::DAYS, true);
            $to = array_search($m[2], self::DAYS, true);
            if ($from !== false && $to !== false) {
                $days = [];
                for ($d = $from; ; $d = ($d + 1) % 7) {
                    $days[] = $d + 1;
                    if ($d === $to) {
                        break;
                    }
                }

                return $days;
            }
        }
        $days = [];
        foreach (self::DAYS as $i => $name) {
            if (str_contains($text, $name)) {
                $days[] = $i + 1;
            }
        }

        return $days ?: [1, 2, 3, 4, 5, 6];
    }

    public function openingOn(CarbonInterface $day): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $this->policy('opening_time', '09:00')));

        return Carbon::instance($day)->setTime($h, $m);
    }

    public function closingOn(CarbonInterface $day): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $this->policy('closing_time', '20:00')));

        return Carbon::instance($day)->setTime($h, $m);
    }

    /**
     * Why this start time can't be booked, or null if it is inside the rules.
     * (Calendar free/busy is checked separately.)
     */
    public function violation(CarbonInterface $start, ?string $tonnage): ?string
    {
        $end = Carbon::instance($start)->addHours($this->slotHours($tonnage));

        if ($start->lessThanOrEqualTo($this->now())) {
            return 'This time is in the past.';
        }
        if ($start->greaterThan($this->now()->addDays(60))) {
            return 'Bookings can be made up to 60 days ahead.';
        }
        if (! in_array($start->dayOfWeekIso, $this->workingDays(), true)) {
            return 'Closed on '.$start->format('l').'. Working days: '.$this->policy('working_days').'.';
        }
        if ($start->lessThan($this->openingOn($start))) {
            return 'Before opening time. Hours: '.$this->hoursText().'.';
        }
        if ($end->greaterThan($this->closingOn($start))) {
            $latest = $this->closingOn($start)->subHours($this->slotHours($tonnage));

            return sprintf(
                'The job takes up to %d hours and must finish by closing (%s). Latest start that day: %s.',
                $this->slotHours($tonnage),
                $this->closingOn($start)->format('g:i A'),
                $latest->format('g:i A'),
            );
        }

        return null;
    }

    public function hoursText(): string
    {
        return sprintf(
            '%s, %s to %s',
            $this->policy('working_days', 'Monday to Saturday'),
            Carbon::createFromFormat('H:i', $this->policy('opening_time', '09:00'))->format('g:i A'),
            Carbon::createFromFormat('H:i', $this->policy('closing_time', '20:00'))->format('g:i A'),
        );
    }
}
