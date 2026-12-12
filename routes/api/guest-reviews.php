<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Messaging\GuestReviewController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The host's review of a guest, from the guest's chat
|--------------------------------------------------------------------------
|
| Reading where it stands is reading the thread. Writing, drafting and
| posting it are `reviews.respond`: a review of a guest goes out under the
| business's name. Posting is only ever a person's confirmed click.
|
*/

Route::prefix('conversations/{conversation}/guest-review')->name('conversations.guest-review.')->group(function (): void {
    Route::get('/', [GuestReviewController::class, 'show'])
        ->middleware('permission:messages.view')->name('show');

    Route::put('/', [GuestReviewController::class, 'save'])
        ->middleware('permission:reviews.respond')->name('save');

    // Asks the property's agent, which can be a model somebody pays for.
    Route::post('draft', [GuestReviewController::class, 'draft'])
        ->middleware(['permission:reviews.respond', 'throttle:10,1'])->name('draft');

    Route::post('post', [GuestReviewController::class, 'post'])
        ->middleware('permission:reviews.respond')->name('post');

    Route::post('posted-by-hand', [GuestReviewController::class, 'postedByHand'])
        ->middleware('permission:reviews.respond')->name('posted-by-hand');
});
