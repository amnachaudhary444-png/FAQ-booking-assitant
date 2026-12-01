<?php

namespace Database\Seeders;

use App\Models\BusinessPolicy;
use Illuminate\Database\Seeder;

class BusinessPolicySeeder extends Seeder
{
    public function run(): void
    {
        $policies = [
            // From the brief
            '1_ton_charge' => '2000',
            '15_ton_charge' => '2000',
            '1_ton_time' => '2 to 3 hours',
            '15_ton_time' => '3 to 4 hours',
            'warranty_days' => '30',

            // Business facts the assistant and the booking rules need.
            // Kept in the database so nothing is hard-coded in the prompt.
            'business_name' => 'AC Installation Okara',
            'services' => '1 Ton and 1.5 Ton Split / Inverter AC installation',
            'location' => 'Okara, Punjab, Pakistan',
            'working_days' => 'Monday to Saturday',
            'opening_time' => '09:00',
            'closing_time' => '20:00',
            'currency' => 'Rs.',
            // Calendar block length per job (upper end of the job time above).
            // A job must finish by closing_time.
            '1_ton_slot_hours' => '3',
            '15_ton_slot_hours' => '4',
        ];

        foreach ($policies as $key => $value) {
            BusinessPolicy::updateOrCreate(['key' => (string) $key], ['value' => $value]);
        }
    }
}
