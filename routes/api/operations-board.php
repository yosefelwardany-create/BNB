<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\CardChatController;
use App\Http\Controllers\Api\V1\Operations\OperationsBoardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Operations board (round 11)
|--------------------------------------------------------------------------
|
| The board the property agents keep: cards (the existing tasks) in four
| columns, what each bot and person changed and why, undo, the cards taken
| off the board, the mini chat with a card's bot, and the switch that turns
| the bots off. Reading follows the task read permission and changing
| follows the task update permission; which cards a caller may see or touch
| is decided by the task policy, as for the tasks API.
|
| Nothing here sends anything to a guest or to anybody outside Habitat.
|
*/

Route::prefix('operations')->name('operations.board.')->group(function (): void {
    Route::get('board', [OperationsBoardController::class, 'board'])
        ->middleware('permission:tasks.view,tasks.view_own')->name('show');

    Route::post('cards', [OperationsBoardController::class, 'store'])
        ->middleware('permission:tasks.create')->name('cards.store');

    Route::patch('cards/{card}', [OperationsBoardController::class, 'update'])
        ->middleware('permission:tasks.update,tasks.complete')->name('cards.update');

    Route::delete('cards/{card}', [OperationsBoardController::class, 'destroy'])
        ->middleware(['permission:tasks.view', 'permission:tasks.update'])->name('cards.destroy');

    Route::get('cards/{card}/history', [OperationsBoardController::class, 'history'])
        ->middleware('permission:tasks.view,tasks.view_own')->name('cards.history');

    Route::post('cards/{card}/restore', [OperationsBoardController::class, 'restore'])
        ->middleware(['permission:tasks.view', 'permission:tasks.update'])->name('cards.restore');

    Route::post('changes/{change}/undo', [OperationsBoardController::class, 'undo'])
        ->middleware(['permission:tasks.view', 'permission:tasks.update'])->name('changes.undo');

    Route::get('removed', [OperationsBoardController::class, 'removed'])
        ->middleware('permission:tasks.view')->name('removed');

    Route::get('cards/{card}/chat', [CardChatController::class, 'index'])
        ->middleware('permission:tasks.view,tasks.view_own')->name('cards.chat.index');

    Route::post('cards/{card}/chat', [CardChatController::class, 'store'])
        ->middleware(['permission:tasks.view,tasks.view_own', 'throttle:30,1'])->name('cards.chat.store');

    Route::get('settings', [OperationsBoardController::class, 'settings'])
        ->middleware('permission:tasks.view,tasks.view_own')->name('settings.show');

    Route::put('settings', [OperationsBoardController::class, 'updateSettings'])
        ->middleware('permission:tasks.view')->name('settings.update');
});
