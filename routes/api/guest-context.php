<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Messaging\GuestContextController;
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
*/

Route::prefix('conversations')->name('conversations.')->group(function (): void {
    Route::get('{conversation}/context', [GuestContextController::class, 'show'])
        ->middleware('permission:messages.view')->name('context');
});
