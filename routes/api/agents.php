<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Agents\AgentGroupController;
use App\Http\Controllers\Api\V1\Agents\AgentHubController;
use App\Http\Controllers\Api\V1\Agents\AgentSentMessagesController;
use App\Http\Controllers\Api\V1\Agents\KnowledgeShareController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Every agent at once
|--------------------------------------------------------------------------
|
| The hub: one card per property the caller may see, one switch flipped on
| several agents together, named groups of agents, and sharing one agent's
| knowledge entry with others. The switch needs the same permission as a single
| property's agent settings, and each property is authorised again inside, so
| a member limited to some properties cannot reach the others through a batch.
| Nothing here sends a message.
|
*/

Route::prefix('agents')->name('agents.')->group(function (): void {
    Route::get('/', [AgentHubController::class, 'index'])
        ->middleware('permission:properties.view')->name('index');
    // The activity log: messages each agent sent, per day, and each one with
    // what it answered. It quotes guests, so it needs the inbox's permission.
    Route::get('sent-messages', [AgentSentMessagesController::class, 'index'])
        ->middleware(['permission:messages.view', 'permission:properties.view'])->name('sent-messages');
    Route::post('bulk', [AgentHubController::class, 'bulk'])
        ->middleware(['permission:properties.update', 'throttle:30,1'])->name('bulk');

    // Named groups of agents, to choose several in one click. A group grants
    // nothing: what is done to its agents is checked per property.
    Route::get('groups', [AgentGroupController::class, 'index'])
        ->middleware('permission:properties.view')->name('groups.index');
    Route::post('groups', [AgentGroupController::class, 'store'])
        ->middleware(['permission:properties.update', 'throttle:30,1'])->name('groups.store');
    Route::patch('groups/{group}', [AgentGroupController::class, 'update'])
        ->middleware(['permission:properties.update', 'throttle:30,1'])->name('groups.update');
    Route::delete('groups/{group}', [AgentGroupController::class, 'destroy'])
        ->middleware(['permission:properties.update', 'throttle:30,1'])->name('groups.destroy');

    // One knowledge entry, added to other agents' knowledge bases after a
    // person has seen the text and the list. Each target is checked like a
    // manual save to it; `preview` writes nothing.
    Route::post('knowledge-shares/preview', [KnowledgeShareController::class, 'preview'])
        ->middleware(['permission:properties.update', 'throttle:60,1'])->name('knowledge-shares.preview');
    Route::post('knowledge-shares', [KnowledgeShareController::class, 'store'])
        ->middleware(['permission:properties.update', 'throttle:20,1'])->name('knowledge-shares.store');
});
