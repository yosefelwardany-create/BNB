<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Experience\GeneratedDocumentController;
use App\Http\Controllers\Api\V1\Reservations\AlterationRequestController;
use App\Http\Controllers\Api\V1\Reservations\CalendarController;
use App\Http\Controllers\Api\V1\Reservations\InquiryAnswerController;
use App\Http\Controllers\Api\V1\Reservations\ReservationAdjustmentController;
use App\Http\Controllers\Api\V1\Reservations\ReservationController;
use App\Http\Controllers\Api\V1\Reservations\ReservationFeeClaimController;
use App\Http\Controllers\Api\V1\Reservations\WebsiteRequestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Reservations and the calendar
|--------------------------------------------------------------------------
*/

Route::prefix('reservations')->name('reservations.')->group(function (): void {
    Route::get('/', [ReservationController::class, 'index'])
        ->middleware('permission:reservations.view')->name('index');

    // Pricing a stay is a read, not a booking, so it needs only view access.
    Route::post('quote', [ReservationController::class, 'quote'])
        ->middleware('permission:reservations.view')->name('quote');

    Route::post('/', [ReservationController::class, 'store'])
        ->middleware('permission:reservations.create')->name('store');

    Route::get('{reservation}', [ReservationController::class, 'show'])
        ->middleware('permission:reservations.view')->name('show');

    // Changing dates, unit or occupancy re-prices and re-checks availability.
    Route::patch('{reservation}', [ReservationController::class, 'update'])
        ->middleware('permission:reservations.update')->name('update');

    // Notes and arrival times: no inventory or price consequences.
    Route::patch('{reservation}/details', [ReservationController::class, 'updateDetails'])
        ->middleware('permission:reservations.update')->name('details');

    Route::post('{reservation}/{action}', [ReservationController::class, 'transition'])
        ->whereIn('action', ['confirm', 'check-in', 'check-out', 'no-show'])
        ->middleware('permission:reservations.update,reservations.checkin')
        ->name('transition');

    Route::post('{reservation}/invoice', [GeneratedDocumentController::class, 'invoice'])
        ->middleware('permission:reservations.view')->name('invoice');

    Route::get('{reservation}/refund-preview', [ReservationController::class, 'refundPreview'])
        ->middleware('permission:reservations.view')->name('refund-preview');

    Route::post('{reservation}/cancel', [ReservationController::class, 'cancel'])
        ->middleware('permission:reservations.cancel')->name('cancel');

    Route::post('{reservation}/reinstate', [ReservationController::class, 'reinstate'])
        ->middleware('permission:reservations.reinstate')->name('reinstate');

    // The guest's portal link. Gated on viewing rather than updating: sending
    // somebody the link to their own booking is not a change to it.
    Route::post('{reservation}/portal-link', [ReservationController::class, 'portalLink'])
        ->middleware('permission:reservations.view')->name('portal-link');

    Route::post('{reservation}/charges', [ReservationController::class, 'addCharge'])
        ->middleware('permission:reservations.update')->name('charges.store');

    // The host's answer to a request to book made on a booking website.
    Route::post('{reservation}/website-request/accept', [WebsiteRequestController::class, 'accept'])
        ->middleware('permission:reservations.update')->name('website-request.accept');

    Route::post('{reservation}/website-request/decline', [WebsiteRequestController::class, 'decline'])
        ->middleware('permission:reservations.update')->name('website-request.decline');

    // "Adjust reservation": the booked rate, a live price for a change, saved
    // adjustments and the booking's history. Nothing here changes the booking
    // or places a change request on a channel; Channex has no way to.
    Route::get('{reservation}/adjustments', [ReservationAdjustmentController::class, 'overview'])
        ->middleware('permission:reservations.view')->name('adjustments.index');

    Route::post('{reservation}/adjustments/preview', [ReservationAdjustmentController::class, 'preview'])
        ->middleware('permission:reservations.view')->name('adjustments.preview');

    Route::post('{reservation}/adjustments', [ReservationAdjustmentController::class, 'store'])
        ->middleware('permission:reservations.update')->name('adjustments.store');

    Route::patch('{reservation}/adjustments/{adjustment}', [ReservationAdjustmentController::class, 'update'])
        ->middleware('permission:reservations.update')->name('adjustments.update');

    // Posts a message to the guest, so it needs both: two middleware, each
    // its own check (a comma inside one means either).
    Route::post('{reservation}/adjustments/{adjustment}/notify', [ReservationAdjustmentController::class, 'notify'])
        ->middleware(['permission:reservations.update', 'permission:messages.send'])->name('adjustments.notify');

    Route::get('{reservation}/revisions', [ReservationAdjustmentController::class, 'revisions'])
        ->middleware('permission:reservations.view')->name('revisions');

    // A guest's own change request. Answering it answers the guest on Airbnb.
    Route::get('{reservation}/alteration-requests', [AlterationRequestController::class, 'index'])
        ->middleware('permission:reservations.view')->name('alteration-requests.index');

    // Pre-approve an Airbnb inquiry or send it a special offer: a person's
    // confirmed decision, sent through Channex. There is no decline.
    Route::post('{reservation}/inquiry-answer', [InquiryAnswerController::class, 'store'])
        ->middleware('permission:messages.send')->name('inquiry-answer.store');

    Route::post('{reservation}/alteration-requests/{alterationRequest}/resolve', [AlterationRequestController::class, 'resolve'])
        ->middleware(['permission:reservations.update', 'permission:messages.send'])->name('alteration-requests.resolve');

    /*
     * Round 8: "Fees & claims" — extra fees and damage claims, tracked with
     * their photos. Not `charges`, which are the booking's price lines.
     * Nothing here charges a guest or files a claim on a channel; reading is
     * viewing the booking, any change is updating it.
     */
    Route::get('{reservation}/fee-claims', [ReservationFeeClaimController::class, 'index'])
        ->middleware('permission:reservations.view')->name('fee-claims.index');
    Route::post('{reservation}/fee-claims', [ReservationFeeClaimController::class, 'store'])
        ->middleware('permission:reservations.update')->name('fee-claims.store');
    Route::patch('{reservation}/fee-claims/{claim}', [ReservationFeeClaimController::class, 'update'])
        ->middleware('permission:reservations.update')->name('fee-claims.update');
    Route::post('{reservation}/fee-claims/{claim}/status', [ReservationFeeClaimController::class, 'status'])
        ->middleware('permission:reservations.update')->name('fee-claims.status');
    Route::post('{reservation}/fee-claims/{claim}/evidence', [ReservationFeeClaimController::class, 'addEvidence'])
        ->middleware(['permission:reservations.update', 'throttle:60,1'])->name('fee-claims.evidence.store');
    Route::delete('{reservation}/fee-claims/{claim}/evidence/{evidence}', [ReservationFeeClaimController::class, 'removeEvidence'])
        ->middleware('permission:reservations.update')->name('fee-claims.evidence.destroy');
    Route::get('{reservation}/fee-claims/{claim}/evidence/{evidence}', [ReservationFeeClaimController::class, 'showEvidence'])
        ->middleware('permission:reservations.view')->name('fee-claims.evidence.show');

    // A change the guest asked for by message, logged from the thread.
    // Changes nothing, so reading the booking and the inbox is enough.
    Route::post('{reservation}/alteration-requests', [AlterationRequestController::class, 'store'])
        ->middleware(['permission:reservations.view', 'permission:messages.view'])->name('alteration-requests.store');
});

Route::prefix('calendar')->name('calendar.')->group(function (): void {
    Route::get('/', [CalendarController::class, 'index'])
        ->middleware('permission:calendar.view')->name('index');

    Route::post('check', [CalendarController::class, 'check'])
        ->middleware('permission:calendar.view')->name('check');

    Route::patch('listings/{listing}/days', [CalendarController::class, 'updateDays'])
        ->middleware('permission:calendar.update')->name('days.update');

    // The month view: its rail of listings, and one listing's sidebar.
    Route::get('listings', [CalendarController::class, 'listings'])
        ->middleware('permission:calendar.view')->name('listings');

    Route::get('listings/{listing}/summary', [CalendarController::class, 'summary'])
        ->middleware('permission:calendar.view')->name('listings.summary');

    Route::post('blocks', [CalendarController::class, 'storeBlock'])
        ->middleware('permission:calendar.update')->name('blocks.store');

    Route::delete('blocks/{block}', [CalendarController::class, 'destroyBlock'])
        ->middleware('permission:calendar.update')->name('blocks.destroy');
});
