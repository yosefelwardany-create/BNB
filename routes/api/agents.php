<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Agents\AgentHubController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Every agent at once
|--------------------------------------------------------------------------
|
| The hub: one card per property the caller may see, and one switch flipped on
| several agents together. The switch needs the same permission as a single
| property's agent settings, and each property is authorised again inside, so
| a member limited to some properties cannot reach the others through a batch.
| Nothing here sends a message.
|
*/

Route::prefix('agents')->name('agents.')->group(function (): void {
    Route::get('/', [AgentHubController::class, 'index'])
        ->middleware('permission:properties.view')->name('index');
    Route::post('bulk', [AgentHubController::class, 'bulk'])
        ->middleware(['permission:properties.update', 'throttle:30,1'])->name('bulk');
});
