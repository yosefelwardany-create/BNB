<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Home\HomeActionController;
use App\Http\Controllers\Api\V1\Home\HomeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Habitat Home
|--------------------------------------------------------------------------
|
| The signed-in homepage: the room, and one private conversation per person
| per workspace day. Everything needs sight of the properties; what each
| answer may show and each change may touch is checked again inside, tool by
| tool and property by property.
|
| A POST to `actions` makes a preview. Only `confirm` changes anything.
|
*/

Route::prefix('home')->name('home.')->middleware('permission:properties.view')->group(function (): void {
    Route::get('room', [HomeController::class, 'room'])->middleware('throttle:120,1')->name('room');
    Route::post('visit', [HomeController::class, 'visit'])->middleware('throttle:60,1')->name('visit');
    Route::get('today', [HomeController::class, 'today'])->middleware('throttle:240,1')->name('today');
    Route::get('days', [HomeController::class, 'days'])->middleware('throttle:60,1')->name('days');
    Route::get('days/{date}', [HomeController::class, 'day'])->where('date', '\d{4}-\d{2}-\d{2}')->middleware('throttle:60,1')->name('day');
    Route::put('focus', [HomeController::class, 'focus'])->middleware('throttle:120,1')->name('focus');
    Route::put('drafts', [HomeController::class, 'draft'])->middleware('throttle:240,1')->name('drafts');
    Route::post('messages', [HomeController::class, 'say'])->middleware('throttle:40,1')->name('say');
    Route::post('open', [HomeController::class, 'open'])->middleware('throttle:60,1')->name('open');
    Route::post('carry', [HomeController::class, 'carry'])->middleware('throttle:60,1')->name('carry');

    Route::prefix('actions')->name('actions.')->middleware('throttle:60,1')->group(function (): void {
        Route::post('/', [HomeActionController::class, 'prepare'])->name('prepare');
        Route::post('{action}/confirm', [HomeActionController::class, 'confirm'])->name('confirm');
        Route::post('{action}/cancel', [HomeActionController::class, 'cancel'])->name('cancel');
        Route::post('{action}/retry', [HomeActionController::class, 'retry'])->name('retry');
        Route::post('{action}/undo', [HomeActionController::class, 'undo'])->name('undo');
        Route::post('{action}/elsewhere', [HomeActionController::class, 'elsewhere'])->name('elsewhere');
    });
});
