<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Agents\AgentLearningController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agents learning from finished threads, with approval
|--------------------------------------------------------------------------
|
| Reading the switch, the proposals and the run log needs only sight of the
| property. Everything that changes something — the switch, the schedule,
| approving, rejecting, reviewing now — needs `agents.manage`, which no system
| role below the administrators holds. Approving is the only path from here to
| the knowledge base, and it writes exactly the text that was shown.
|
| Nothing here sends a message or touches the agent brief.
|
*/

Route::prefix('properties/{property}/agent/learning')->name('properties.agent.learning.')->group(function (): void {
    Route::get('/', [AgentLearningController::class, 'show'])
        ->middleware('permission:properties.view')->name('show');
    Route::patch('/', [AgentLearningController::class, 'update'])
        ->middleware(['permission:agents.manage', 'throttle:30,1'])->name('update');

    Route::get('proposals', [AgentLearningController::class, 'proposals'])
        ->middleware('permission:properties.view')->name('proposals');
    Route::post('proposals/{proposal}/approve', [AgentLearningController::class, 'approve'])
        ->middleware(['permission:agents.manage', 'throttle:60,1'])->name('proposals.approve');
    Route::post('proposals/{proposal}/reject', [AgentLearningController::class, 'reject'])
        ->middleware(['permission:agents.manage', 'throttle:60,1'])->name('proposals.reject');
    // A turned-down one, put right by a person: a rewrite from their
    // instruction (a model call, so throttled harder) writes nothing; saving
    // the revision writes exactly the text they saved.
    Route::post('proposals/{proposal}/rewrite', [AgentLearningController::class, 'rewrite'])
        ->middleware(['permission:agents.manage', 'throttle:20,1'])->name('proposals.rewrite');
    Route::post('proposals/{proposal}/revise', [AgentLearningController::class, 'revise'])
        ->middleware(['permission:agents.manage', 'throttle:60,1'])->name('proposals.revise');

    Route::get('runs', [AgentLearningController::class, 'runs'])
        ->middleware('permission:properties.view')->name('runs');
    // A review can call a model somebody pays for, so it is throttled hard.
    Route::post('run', [AgentLearningController::class, 'runNow'])
        ->middleware(['permission:agents.manage', 'throttle:6,1'])->name('run');
});
