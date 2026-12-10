<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Revenue\AutomaticPricingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Manage > Pricing
|--------------------------------------------------------------------------
|
| Each property's pricing mode (Off, Suggest only, Automatic), its
| strategies, its minimum nightly price, the next 30 nights and the log of
| what automatic pricing changed.
|
| Reading needs `revenue.view`, the same as the revenue figures it is judged
| by. Changing anything needs `revenue.manage`. Automatic is only ever turned
| on through `activate`, which takes the confirmation of a preview.
|
*/

Route::prefix('pricing')->name('pricing.')->group(function (): void {
    Route::get('properties', [AutomaticPricingController::class, 'index'])
        ->middleware('permission:revenue.view')->name('properties.index');

    Route::get('properties/{property}', [AutomaticPricingController::class, 'show'])
        ->middleware('permission:revenue.view')->name('properties.show');

    Route::put('properties/{property}', [AutomaticPricingController::class, 'update'])
        ->middleware('permission:revenue.manage')->name('properties.update');

    // What Automatic would change. Reads only.
    Route::get('properties/{property}/preview', [AutomaticPricingController::class, 'preview'])
        ->middleware('permission:revenue.view')->name('properties.preview');

    // The live preview of settings not saved yet. Reads only, so a viewer
    // may use it too.
    Route::get('properties/{property}/draft-preview', [AutomaticPricingController::class, 'draftPreview'])
        ->middleware('permission:revenue.view')->name('properties.draft-preview');

    Route::post('properties/{property}/activate', [AutomaticPricingController::class, 'activate'])
        ->middleware('permission:revenue.manage')->name('properties.activate');

    Route::get('properties/{property}/changes', [AutomaticPricingController::class, 'changes'])
        ->middleware('permission:revenue.view')->name('properties.changes');

    Route::post('changes/{change}/revert', [AutomaticPricingController::class, 'revert'])
        ->middleware('permission:revenue.manage')->name('changes.revert');
});
