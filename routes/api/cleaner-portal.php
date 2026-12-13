<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\CleanerFlagController;
use App\Http\Controllers\Api\V1\Operations\CleanerMediaController;
use App\Http\Controllers\Api\V1\Operations\CleanerPortalController;
use App\Http\Controllers\Api\V1\Operations\TurnoverFlagController;
use App\Http\Middleware\RefuseCleanerPreviewWrites;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The cleaner portal
|--------------------------------------------------------------------------
|
| A cleaner's own turnovers on a phone: their schedule, the way in, the
| checklist, photos and videos, low supplies and reports. Every query is the
| caller's own work (the task policy's "own", as a query); another cleaner's
| turnover answers 404.
|
| A host who assigns cleans (`tasks.assign`) may add `?view_as=<cleaner id>`
| or `?view_as=sample` to any GET and is answered exactly as that cleaner
| would be. Every change carrying `view_as` is refused (403) before it runs.
|
| The permission middleware is the coarse gate; the scope is the portal's.
|
*/

Route::prefix('cleaner/turnovers')
    ->name('cleaner.turnovers.')
    ->middleware(RefuseCleanerPreviewWrites::class)
    ->group(function (): void {
        Route::get('/', [CleanerPortalController::class, 'index'])
            ->middleware('permission:tasks.view,tasks.view_own,tasks.assign')->name('index');

        Route::get('{turnover}', [CleanerPortalController::class, 'show'])
            ->middleware('permission:tasks.view,tasks.view_own,tasks.assign')->name('show');

        Route::post('{turnover}/{action}', [CleanerPortalController::class, 'transition'])
            ->whereIn('action', ['accept', 'start'])
            ->middleware(['permission:tasks.update', 'throttle:60,1'])->name('transition');

        Route::post('{turnover}/ready', [CleanerPortalController::class, 'ready'])
            ->middleware(['permission:tasks.complete', 'throttle:30,1'])->name('ready');

        Route::patch('{turnover}/checklist/{item}', [CleanerPortalController::class, 'checklist'])
            ->middleware(['permission:tasks.update', 'throttle:240,1'])->name('checklist');

        Route::post('{turnover}/media', [CleanerMediaController::class, 'store'])
            ->middleware(['permission:tasks.update', 'throttle:60,1'])->name('media.store');

        Route::delete('{turnover}/media/{media}', [CleanerMediaController::class, 'destroy'])
            ->middleware('permission:tasks.update')->name('media.destroy');

        Route::post('{turnover}/supplies', [CleanerFlagController::class, 'flagSupply'])
            ->middleware(['permission:tasks.update', 'throttle:60,1'])->name('supplies.store');

        Route::delete('{turnover}/supplies/{flag}', [CleanerFlagController::class, 'withdrawSupply'])
            ->middleware('permission:tasks.update')->name('supplies.destroy');

        Route::post('{turnover}/reports', [CleanerFlagController::class, 'report'])
            ->middleware(['permission:tasks.update', 'throttle:30,1'])->name('reports.store');
    });

// What cleaners flagged, for the people running the day (tasks.view, within
// the properties they may see).
Route::prefix('operations')->name('operations.')->group(function (): void {
    Route::get('supply-flags', [TurnoverFlagController::class, 'supplyFlags'])
        ->middleware('permission:tasks.view')->name('supply-flags.index');

    Route::post('supply-flags/{flag}/resolve', [TurnoverFlagController::class, 'resolve'])
        ->middleware('permission:tasks.view')->name('supply-flags.resolve');

    Route::get('turnover-reports', [TurnoverFlagController::class, 'reports'])
        ->middleware('permission:tasks.view')->name('turnover-reports.index');
});
