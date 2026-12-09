<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Experience\ReviewDraftController;
use App\Http\Controllers\Api\V1\Experience\ReviewSettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Review replies
|--------------------------------------------------------------------------
|
| Which properties the Reviews screen covers, how the bot answers each one's
| reviews, and a person's decision on the bot's draft. Replying by hand is
| `POST reviews/{review}/response`, in experience.php.
|
| `review-settings` rather than `reviews/settings`, so it can never be read as
| a review id by the routes beside it.
|
*/

Route::prefix('review-settings')->name('review-settings.')->group(function (): void {
    Route::get('/', [ReviewSettingsController::class, 'show'])
        ->middleware('permission:reviews.view,reservations.view')->name('show');

    // What the screen shows, what is imported and what the bot may answer,
    // for the whole account.
    Route::put('properties', [ReviewSettingsController::class, 'selectProperties'])
        ->middleware('permission:reviews.respond,reviews.auto_reply')->name('properties');

    // Off, Draft for approval or Automatic. Off unless a person chooses.
    Route::put('properties/{property}', [ReviewSettingsController::class, 'replyMode'])
        ->middleware('permission:reviews.auto_reply')->name('reply-mode');
});

Route::prefix('reviews/{review}/draft')->name('reviews.draft.')->group(function (): void {
    // Posts exactly the text sent, which is the text the person approved.
    Route::post('approve', [ReviewDraftController::class, 'approve'])
        ->middleware('permission:reviews.respond')->name('approve');

    Route::post('reject', [ReviewDraftController::class, 'reject'])
        ->middleware('permission:reviews.respond')->name('reject');
});
