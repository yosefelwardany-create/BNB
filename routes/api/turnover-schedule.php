<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\TaskMediaController;
use App\Http\Controllers\Api\V1\Operations\TurnoverScheduleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The host's turnover schedule
|--------------------------------------------------------------------------
|
| Month, week and agenda over every turnover a host may see, one turnover's
| detail, and what a host does about one: send it back for a re-clean, clear
| an issue, or turn a cleaner's photo or video into a maintenance ticket or a
| damage claim on the booking.
|
| Host-only: each controller also asks for `tasks.view` (a cleaner never holds
| it) and checks the property against the person's restricted list.
|
*/

Route::prefix('operations/turnovers')->name('operations.turnovers.')->group(function (): void {
    Route::get('schedule', [TurnoverScheduleController::class, 'index'])
        ->middleware('permission:tasks.view')->name('schedule');

    Route::get('schedule/{task}', [TurnoverScheduleController::class, 'show'])
        ->middleware('permission:tasks.view')->name('schedule.show');

    Route::post('{task}/reclean', [TurnoverScheduleController::class, 'reclean'])
        ->middleware(['permission:tasks.create,tasks.assign', 'throttle:30,1'])->name('reclean');

    Route::post('{task}/clear-issue', [TurnoverScheduleController::class, 'clearIssue'])
        ->middleware(['permission:tasks.update,tasks.assign', 'throttle:30,1'])->name('clear-issue');
});

Route::prefix('operations/task-media')->name('operations.task-media.')->group(function (): void {
    Route::post('{photo}/maintenance-ticket', [TaskMediaController::class, 'maintenanceTicket'])
        ->middleware(['permission:tasks.create', 'throttle:30,1'])->name('maintenance-ticket');

    Route::post('{photo}/damage-claim', [TaskMediaController::class, 'damageClaim'])
        ->middleware(['permission:reservations.update', 'throttle:30,1'])->name('damage-claim');
});
