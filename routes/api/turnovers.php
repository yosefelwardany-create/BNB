<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\TurnoverController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Today's turnovers
|--------------------------------------------------------------------------
|
| The cleaner's day on a phone: each departure, the next arrival, what changed
| and what housekeeping must know, and "Mark unit ready" with photo proof.
|
| The middleware is the coarse gate. Which turnovers somebody sees, and which
| clean they may complete, is the task policy's: a housekeeper holds
| `tasks.complete` but only over their own rota.
|
*/

Route::prefix('operations/turnovers')->name('operations.turnovers.')->group(function (): void {
    Route::get('/', [TurnoverController::class, 'index'])
        ->middleware('permission:tasks.view,tasks.view_own')->name('index');

    Route::post('{task}/ready', [TurnoverController::class, 'ready'])
        ->middleware(['permission:tasks.complete', 'throttle:30,1'])->name('ready');
});
