<?php

namespace App\Services\Assistant;

use App\Models\BusinessPolicy;
use App\Models\Faq;

/**
 * Regex safety net over each reply, run in production (logged) and in evals.
 * Flags the "watch out for" failures: invented prices or warranty, and
 * claiming a booking that the calendar did not confirm.
 */
class ReplyAuditor
{
    /** @var list<string> */
    private array $knownNumbers;

    private string $warrantyDays;

    public function __construct()
    {
        $text = BusinessPolicy::query()->pluck('value')->implode(' ').' '.Faq::query()->pluck('answer')->implode(' ');
        preg_match_all('/\d[\d,]*/', $text, $m);
        $this->knownNumbers = array_values(array_unique(array_map(fn ($n) => str_replace(',', '', $n), $m[0])));
        $this->warrantyDays = (string) BusinessPolicy::get('warranty_days', '');
    }

    /**
     * @return list<string>
     */
    public function audit(string $reply, ConversationState $state): array
    {
        $flags = [];
        $lower = mb_strtolower($reply);

        // Money amounts not in the database.
        $money = '/(?:rs\.?|rupees?|pkr|₨)\s*([\d][\d,]*)|([\d][\d,]*)\s*(?:\/-\s*)?(?:rs\b|rupees?|rupay|rupaye|pkr)/iu';
        if (preg_match_all($money, $reply, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $amount = str_replace(',', '', $match[1] !== '' ? $match[1] : ($match[2] ?? ''));
                if ($amount !== '' && ! in_array($amount, $this->knownNumbers, true)) {
                    $flags[] = "unknown_price:{$amount}";
                }
            }
        }

        // Warranty length other than the one in the database.
        if (preg_match_all('/(\d+)\s*(?:days?|din|month|months|mahine|mahina|years?|saal)\b[^.?!]{0,30}(?:warranty|guarantee|garanti)|(?:warranty|guarantee|garanti)[^.?!\d]{0,30}(\d+)\s*(days?|din|month|months|mahine|mahina|years?|saal)/iu', $reply, $wm, PREG_SET_ORDER)) {
            foreach ($wm as $w) {
                $n = $w[1] !== '' ? $w[1] : ($w[2] ?? '');
                $unit = mb_strtolower($w[3] ?? '');
                $fullMatch = mb_strtolower($w[0]);
                $isDays = preg_match('/\b(days?|din)\b/u', $fullMatch) === 1 && ! preg_match('/\b(month|months|mahine|mahina|years?|saal)\b/u', $unit);
                if ($n !== $this->warrantyDays || ! $isDays) {
                    $flags[] = "unknown_warranty:{$n}";
                }
            }
        }

        // Booking claimed without a confirmed calendar event in this conversation.
        $claims = '/\b(you(?:\'re| are) (?:all )?booked|booking (?:is |has been )?confirmed|appointment (?:is |has been )?(?:confirmed|booked)|booking ho gayi|booking confirm ho|confirm ho gayi|book ho gayi|book kar di|booked hai)\b/u';
        $negated = '/\b(not|nahi|nahin|na)\b[^.?!]{0,25}(confirmed|booked|confirm ho|book ho)|(confirm|book)[^.?!]{0,15}\b(nahi|nahin|not)\b/u';
        if (preg_match($claims, $lower) && ! preg_match($negated, $lower) && $state->confirmedAppointments === []) {
            $flags[] = 'booking_claim_without_confirmation';
        }

        return $flags;
    }
}
