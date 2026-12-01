<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 20);
            $table->string('address', 500);
            $table->string('tonnage', 10);          // "1 Ton" | "1.5 Ton"
            $table->date('date');
            $table->time('time');
            $table->string('google_event_id')->nullable();
            // pending  -> row saved, calendar event not created yet
            // confirmed -> Google Calendar event created successfully
            // failed   -> calendar call failed; NOT a booking
            $table->string('status', 20)->default('pending');
            $table->string('source', 20)->default('chat'); // chat | form
            $table->timestamps();

            $table->index(['date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
