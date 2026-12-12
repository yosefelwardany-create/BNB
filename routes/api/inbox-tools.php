<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Messaging\ConversationStayController;
use App\Http\Controllers\Api\V1\Properties\AirbnbBookingLinkController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Inbox tools: the stay beside a thread, other listings, booking links
|--------------------------------------------------------------------------
|
| Reading tools for whoever reads the thread or sees the property. None of
| them sends anything to a guest: links and suggestions go into the
| composer, and a person sends them.
|
| Permissions: the conversation routes need `messages.view` and the
| conversation's own policy (organisation and property restrictions), so a
| restricted member reaches only their properties' threads, and "other
| listings" searches only their properties. "Translate this chat" changes
| how that one thread reads for everybody who reads it (the guest sees
| nothing), so reading the thread is enough to switch it. A listing's Airbnb
| link is read with `properties.view` and changed with `properties.update`,
| both through the property's policy.
|
*/

Route::prefix('conversations')->name('conversations.')->group(function (): void {
    // The stay: booking details, cancellation standing, link, defaults.
    Route::get('{conversation}/stay', [ConversationStayController::class, 'show'])
        ->middleware('permission:messages.view')->name('stay');

    // Other listings free for the dates, priced, with a suggestion to insert.
    Route::get('{conversation}/alternatives', [ConversationStayController::class, 'alternatives'])
        ->middleware(['permission:messages.view', 'throttle:60,1'])->name('alternatives');

    // Translate this chat, or stop: how the thread is read, never a send.
    Route::patch('{conversation}/translation', [ConversationStayController::class, 'translation'])
        ->middleware('permission:messages.view')->name('translation');
});

// Each listing's Airbnb booking link: copied by whoever sees the property,
// changed by whoever may change it.
Route::get('properties/{property}/airbnb-links', [AirbnbBookingLinkController::class, 'index'])
    ->middleware('permission:properties.view')->name('properties.airbnb-links');
Route::patch('listings/{listing}/airbnb-link', [AirbnbBookingLinkController::class, 'update'])
    ->middleware('permission:properties.update')->name('listings.airbnb-link');
