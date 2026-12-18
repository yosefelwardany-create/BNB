<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Revenue\PricingAssistantController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The pricing bot
|--------------------------------------------------------------------------
|
| One bot for every property: insights, suggestions (stored as a run so
| that Accept applies exactly what was shown), accepted batches and their
| undo, and a chat per person per scope.
|
| Reading and chatting need `revenue.view`, like the Pricing page. Accepting
| and undoing need what changing a night's price by hand needs:
| `calendar.update` here, and `listings.update` on each listing (checked per
| listing, with the person's property restrictions). A suggested setting
| also needs `revenue.manage`, like the Pricing page's settings save.
|
*/

Route::prefix('pricing/assistant')->name('pricing.assistant.')->group(function (): void {
    Route::get('insights', [PricingAssistantController::class, 'insights'])
        ->middleware('permission:revenue.view')->name('insights');

    // Runs the algorithm over every property in scope: throttled.
    Route::post('suggestions', [PricingAssistantController::class, 'suggestions'])
        ->middleware(['permission:revenue.view', 'throttle:20,1'])->name('suggestions');

    Route::get('batches', [PricingAssistantController::class, 'batches'])
        ->middleware('permission:revenue.view')->name('batches.index');

    Route::post('batches', [PricingAssistantController::class, 'accept'])
        ->middleware(['permission:calendar.update', 'throttle:30,1'])->name('batches.store');

    Route::post('batches/{batch}/undo', [PricingAssistantController::class, 'undo'])
        ->middleware(['permission:calendar.update', 'throttle:30,1'])->name('batches.undo');

    Route::get('chat', [PricingAssistantController::class, 'chat'])
        ->middleware('permission:revenue.view')->name('chat.show');

    // May call a language model: throttled.
    Route::post('chat', [PricingAssistantController::class, 'ask'])
        ->middleware(['permission:revenue.view', 'throttle:30,1'])->name('chat.ask');

    Route::delete('chat', [PricingAssistantController::class, 'clear'])
        ->middleware('permission:revenue.view')->name('chat.clear');
});
