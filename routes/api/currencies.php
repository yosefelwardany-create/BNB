<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\CurrencyController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Currencies
|--------------------------------------------------------------------------
|
| Settings > Currencies and the rates the calendar converts with. Reading is
| open to whoever sees the calendar or the account's settings; changing
| anything is an account setting (`organization.update`). Nothing here
| changes a price or what a channel is sent.
|
*/

Route::prefix('currencies')->name('currencies.')->group(function (): void {
    Route::get('/', [CurrencyController::class, 'index'])
        ->middleware('permission:organization.view,calendar.view')->name('index');

    Route::post('/', [CurrencyController::class, 'store'])
        ->middleware('permission:organization.update')->name('store');

    Route::patch('settings', [CurrencyController::class, 'updateSettings'])
        ->middleware('permission:organization.update')->name('settings.update');

    // Asks a public source on demand, so a little slower than a click.
    Route::post('fetch', [CurrencyController::class, 'fetch'])
        ->middleware(['permission:organization.update', 'throttle:6,1'])->name('fetch');

    Route::put('overrides', [CurrencyController::class, 'setOverride'])
        ->middleware('permission:organization.update')->name('overrides.set');

    Route::delete('overrides/{override}', [CurrencyController::class, 'clearOverride'])
        ->middleware('permission:organization.update')->whereUlid('override')->name('overrides.clear');

    Route::delete('{currency}', [CurrencyController::class, 'destroy'])
        ->middleware('permission:organization.update')->whereUlid('currency')->name('destroy');
});
