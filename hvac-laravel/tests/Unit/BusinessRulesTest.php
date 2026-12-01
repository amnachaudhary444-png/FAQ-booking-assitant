<?php

namespace Tests\Unit;

use App\Services\Booking\BusinessRules;
use Tests\TestCase;

class BusinessRulesTest extends TestCase
{
    public function test_normalizes_tonnage(): void
    {
        $this->assertSame('1 Ton', BusinessRules::normalizeTonnage('1'));
        $this->assertSame('1 Ton', BusinessRules::normalizeTonnage('1 ton'));
        $this->assertSame('1.5 Ton', BusinessRules::normalizeTonnage('1.5 Ton'));
        $this->assertSame('1.5 Ton', BusinessRules::normalizeTonnage('dedh ton'));
        $this->assertNull(BusinessRules::normalizeTonnage('2 ton'));
    }

    public function test_normalizes_pakistani_phone_numbers(): void
    {
        $this->assertSame('03001234567', BusinessRules::normalizePhone('0300-1234567'));
        $this->assertSame('03001234567', BusinessRules::normalizePhone('+92 300 1234567'));
        $this->assertSame('03001234567', BusinessRules::normalizePhone('923001234567'));
        $this->assertNull(BusinessRules::normalizePhone('12345'));
        $this->assertNull(BusinessRules::normalizePhone('call me'));
    }

    public function test_working_days_and_hours_come_from_policies(): void
    {
        $rules = app(BusinessRules::class);
        $this->assertSame([1, 2, 3, 4, 5, 6], $rules->workingDays());
        $this->assertSame('Monday to Saturday, 9:00 AM to 8:00 PM', $rules->hoursText());
    }

    public function test_slot_rules(): void
    {
        $rules = app(BusinessRules::class);

        $this->assertNull($rules->violation($this->at('2026-12-02 09:00'), '1 Ton'));
        $this->assertNull($rules->violation($this->at('2026-12-02 17:00'), '1 Ton'));     // 17-20
        $this->assertNull($rules->violation($this->at('2026-12-02 16:00'), '1.5 Ton'));   // 16-20

        $this->assertStringContainsString('past', $rules->violation($this->at('2026-12-01 09:30'), '1 Ton'));
        $this->assertStringContainsString('Closed on Sunday', $rules->violation($this->at('2026-12-06 11:00'), '1 Ton'));
        $this->assertStringContainsString('Before opening', $rules->violation($this->at('2026-12-02 08:00'), '1 Ton'));
        $this->assertStringContainsString('Latest start that day: 4:00 PM', $rules->violation($this->at('2026-12-02 17:00'), '1.5 Ton'));
        $this->assertStringContainsString('finish by closing', $rules->violation($this->at('2026-12-02 19:30'), '1 Ton'));
    }

    public function test_rejects_malformed_dates(): void
    {
        $rules = app(BusinessRules::class);
        $this->assertNull($rules->parseStart('2026-02-31', '10:00'));
        $this->assertNull($rules->parseStart('tomorrow', '10:00'));
        $this->assertNull($rules->parseStart('2026-12-02', '3pm'));
        $this->assertNotNull($rules->parseStart('2026-12-02', '15:00'));
    }
}
