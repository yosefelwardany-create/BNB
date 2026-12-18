<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\WhatsApp\WhatsAppConnectionController;
use App\Http\Controllers\Api\V1\WhatsApp\WhatsAppTemplateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| WhatsApp Inbox
|--------------------------------------------------------------------------
|
| The organization's WhatsApp Business number, connected through Meta's
| Cloud API, and the approved templates that may be sent once the 24-hour
| customer service window has closed.
|
| Anyone who reads the inbox (`messages.view`) may see whether WhatsApp is
| connected, what number it is and its approved templates; the credentials
| themselves are never returned, only whether each one is saved. Changing
| the connection is `channels.manage`, like any other channel. Sending a
| template is `messages.send` and the conversation's own policy, like any
| other reply.
|
| The conversations themselves are the ordinary conversation endpoints,
| narrowed with `channel=whatsapp`.
|
*/

Route::prefix('whatsapp')->name('whatsapp.')->group(function (): void {
    Route::get('connection', [WhatsAppConnectionController::class, 'show'])
        ->middleware('permission:messages.view')->name('connection.show');

    // Each save and check asks Meta, so both are throttled.
    Route::put('connection', [WhatsAppConnectionController::class, 'update'])
        ->middleware(['permission:channels.manage', 'throttle:20,1'])->name('connection.update');

    Route::post('connection/check', [WhatsAppConnectionController::class, 'check'])
        ->middleware(['permission:channels.manage', 'throttle:20,1'])->name('connection.check');

    Route::delete('connection', [WhatsAppConnectionController::class, 'destroy'])
        ->middleware('permission:channels.manage')->name('connection.destroy');

    Route::get('templates', [WhatsAppTemplateController::class, 'index'])
        ->middleware(['permission:messages.view', 'throttle:60,1'])->name('templates.index');
});

Route::post('conversations/{conversation}/whatsapp-template', [WhatsAppTemplateController::class, 'send'])
    ->middleware(['permission:messages.send', 'throttle:60,1'])->name('conversations.whatsapp-template');
