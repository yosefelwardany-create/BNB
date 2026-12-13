<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\CleanerAssignmentController;
use App\Http\Controllers\Api\V1\Operations\CleanerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Cleaners
|--------------------------------------------------------------------------
|
| A host's cleaner accounts, who cleans which property, and the cleaner
| picker every turnover screen reads (`options`, a contract other screens
| build on: active cleaners, the property's primary first, then its backups,
| then everybody else by name).
|
| The team permissions gate the accounts, as on the team screen. Only the
| cleaner role is ever created or changed here.
|
*/

Route::prefix('operations/cleaners')->name('operations.cleaners.')->group(function (): void {
    Route::get('options', [CleanerController::class, 'options'])
        ->middleware('permission:tasks.assign,users.view')->name('options');

    Route::get('assignments', [CleanerAssignmentController::class, 'index'])
        ->middleware('permission:tasks.assign,properties.update')->name('assignments.index');
    Route::put('assignments/{property}', [CleanerAssignmentController::class, 'update'])
        ->middleware('permission:tasks.assign,properties.update')->name('assignments.update');

    Route::post('assign-unassigned', [CleanerAssignmentController::class, 'assignUnassigned'])
        ->middleware(['permission:tasks.assign', 'throttle:10,1'])->name('assign-unassigned');

    Route::get('/', [CleanerController::class, 'index'])
        ->middleware('permission:users.view,tasks.assign')->name('index');
    Route::post('/', [CleanerController::class, 'store'])
        ->middleware(['permission:users.invite', 'throttle:30,1'])->name('store');

    // A member by user id, somebody invited by the invitation's id.
    Route::patch('{cleaner}', [CleanerController::class, 'update'])
        ->whereUlid('cleaner')->middleware('permission:users.update')->name('update');
    Route::post('{cleaner}/deactivate', [CleanerController::class, 'deactivate'])
        ->whereUlid('cleaner')->middleware('permission:users.deactivate')->name('deactivate');
    Route::post('{cleaner}/reactivate', [CleanerController::class, 'reactivate'])
        ->whereUlid('cleaner')->middleware('permission:users.deactivate')->name('reactivate');
    Route::post('{cleaner}/invitation', [CleanerController::class, 'renewInvitation'])
        ->whereUlid('cleaner')->middleware(['permission:users.invite', 'throttle:30,1'])->name('invitation.renew');
    Route::delete('{cleaner}/invitation', [CleanerController::class, 'withdraw'])
        ->whereUlid('cleaner')->middleware('permission:users.invite')->name('invitation.destroy');
});
