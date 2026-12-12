<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Messaging\GuestContextController;
use App\Http\Controllers\Api\V1\Messaging\StayUpsellController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest context beside a thread
|--------------------------------------------------------------------------
|
| The guest sidebar: who the guest is, the stay, the money, change requests
| waiting, where the arrival details stand (never the code itself) and why
| the thread needs attention. Reading only, for whoever reads the thread:
| `messages.view` and the conversation's own policy, so a restricted member
| reaches only their properties' threads. Money and change requests also
| need `reservations.view`, and the guest's notes `guests.view`.
|
| Offers for the guest's own stay (an extra night in a gap, a late checkout,
| an early check-in) are text for the composer: nothing is sent and the
| booking is not changed. The property's gap-night discount is changed with
| `properties.update` through the property's policy.
|
*/

Route::prefix('conversations')->name('conversations.')->group(function (): void {
    Route::get('{conversation}/context', [GuestContextController::class, 'show'])
        ->middleware('permission:messages.view')->name('context');

    Route::get('{conversation}/upsells', [StayUpsellController::class, 'index'])
        ->middleware(['permission:messages.view', 'throttle:60,1'])->name('upsells');
});

Route::patch('properties/{property}/gap-night-discount', [StayUpsellController::class, 'discount'])
    ->middleware('permission:properties.update')->name('properties.gap-night-discount');
