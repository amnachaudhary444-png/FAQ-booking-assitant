<?php

use App\Http\Middleware\AdminBasicAuth;
use App\Models\Appointment;
use App\Models\BusinessPolicy;
use App\Models\Callback;
use App\Services\Booking\BusinessRules;
use Illuminate\Support\Facades\Route;

Route::get('/', function (BusinessRules $rules) {
    return view('home', [
        'policies' => BusinessPolicy::map(),
        'hours' => $rules->hoursText(),
    ]);
})->name('home');

Route::middleware(AdminBasicAuth::class)->prefix('admin')->group(function () {
    Route::get('/', function (BusinessRules $rules) {
        return view('admin.index', [
            'callbacks' => Callback::where('status', 'open')->latest()->get(),
            'appointments' => Appointment::query()
                ->whereDate('date', '>=', $rules->now()->subDays(14)->format('Y-m-d'))
                ->orderBy('date')->orderBy('time')->limit(200)->get(),
        ]);
    })->name('admin.index');

    Route::post('/callbacks/{callback}/done', function (Callback $callback) {
        $callback->update(['status' => 'done']);

        return redirect()->route('admin.index');
    })->name('admin.callbacks.done');
});
