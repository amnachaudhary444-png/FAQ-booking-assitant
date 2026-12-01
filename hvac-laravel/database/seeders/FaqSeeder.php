<?php

namespace Database\Seeders;

use App\Models\Faq;
use Illuminate\Database\Seeder;

class FaqSeeder extends Seeder
{
    public function run(): void
    {
        $faqs = [
            ['What are 1 ton AC installation charges?', 'Rs. 2000'],
            ['What are 1.5 ton AC installation charges?', 'Rs. 2000'],
            ['How much time does 1 ton installation take?', '2 to 3 hours'],
            ['How much time does 1.5 ton installation take?', '3 to 4 hours'],
            ['Is copper piping and stand included?', 'No, piping and stand are charged separately if needed'],
            ['What is the installation warranty?', '30 days installation warranty'],
            ['Do you install old ACs?', 'Yes, after checking condition'],
            ['What details are required for booking?', 'Name, phone, address, tonnage, date, and time'],
        ];

        foreach ($faqs as [$question, $answer]) {
            Faq::updateOrCreate(['question' => $question], ['answer' => $answer]);
        }
    }
}
