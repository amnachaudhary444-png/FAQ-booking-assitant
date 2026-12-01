<?php

namespace App\Providers;

use Anthropic\Client;
use App\Services\Assistant\AnthropicGateway;
use App\Services\Assistant\ModelGateway;
use App\Services\Booking\BusinessRules;
use App\Services\Calendar\CalendarGateway;
use App\Services\Calendar\FakeCalendar;
use App\Services\Calendar\GoogleCalendarService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CalendarGateway::class, function () {
            return config('assistant.calendar_driver') === 'fake'
                ? new FakeCalendar
                : new GoogleCalendarService;
        });

        // Policies are read once per request.
        $this->app->scoped(BusinessRules::class, fn () => new BusinessRules);

        // Reads ANTHROPIC_API_KEY from the environment.
        $this->app->singleton(Client::class, fn () => new Client);
        $this->app->bind(ModelGateway::class, AnthropicGateway::class);
    }

    public function boot(): void
    {
        //
    }
}
