<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Messaging\AttachmentInsightController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| What the agent saw in a thread's photos and files; tickets raised from them
|--------------------------------------------------------------------------
|
| Reading the readings is reading the thread: `messages.view`, and the
| conversation's own policy restricts a member to their properties. Nothing
| here calls a model in the request: "Read again" queues the reading
| (`messages.send`, like asking for suggestions again). A ticket is created
| through the Operations task service with `tasks.create`; a second click on
| the same file returns the ticket that exists. None of it sends anything to
| a guest.
|
*/

Route::prefix('conversations')->name('conversations.')->group(function (): void {
    Route::get('{conversation}/attachment-insights', [AttachmentInsightController::class, 'index'])
        ->middleware('permission:messages.view')->name('attachment-insights.index');

    Route::post('{conversation}/attachments/{attachment}/reading', [AttachmentInsightController::class, 'read'])
        ->middleware(['permission:messages.send', 'throttle:30,1'])->name('attachments.reading');

    Route::post('{conversation}/attachments/{attachment}/ticket', [AttachmentInsightController::class, 'ticket'])
        ->middleware(['permission:tasks.create', 'throttle:30,1'])->name('attachments.ticket');
});
