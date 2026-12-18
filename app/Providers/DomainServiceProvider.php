<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Automation\Listeners\RunAutomationForEvent;
use App\Domain\Availability\Events\CalendarBlockChanged;
use App\Domain\Availability\Events\CalendarDaysChanged;
use App\Domain\Channels\Listeners\MarkChannelsDirty;
use App\Domain\Channels\Listeners\StopSellingArchivedProperty;
use App\Domain\Events\Contracts\DomainEventContract;
use App\Domain\Events\Listeners\RecordDomainEvent;
use App\Domain\Locks\Listeners\ManageAccessCodesForReservation;
use App\Domain\Operations\Events\TaskAssigned;
use App\Domain\Operations\Events\TaskCreated;
use App\Domain\Operations\Listeners\NotifyAssignedCleaner;
use App\Domain\Operations\Listeners\RunOperationsBots;
use App\Domain\Operations\Listeners\ScheduleTurnoverForReservation;
use App\Domain\Operations\Services\CleanerAccounts;
use App\Domain\Operations\Services\CleanerAssignments;
use App\Domain\Owners\Listeners\AttachPropertyToClientAccount;
use App\Domain\Payments\Events\PaymentFailed;
use App\Domain\Pricing\Events\PricingRuleChanged;
use App\Domain\Pricing\Events\RatePlanChanged;
use App\Domain\Pricing\Listeners\RecomputePricingAfterBooking;
use App\Domain\Properties\Events\PropertyArchived;
use App\Domain\Properties\Events\PropertyCreated;
use App\Domain\Reservations\Events\ReservationCancelled;
use App\Domain\Reservations\Events\ReservationConfirmed;
use App\Domain\Reservations\Events\ReservationCreated;
use App\Domain\Reservations\Events\ReservationModified;
use App\Domain\Users\Models\Membership;
use App\Domain\Webhooks\Listeners\SendEventToWebhooks;
use App\Domain\Websites\Listeners\AnswerRequestWhenStaffDecide;
use App\Domain\Websites\Listeners\AskGuestToPayBalance;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the domain layer together.
 *
 * Domain events are the integration seam of the whole product: a single
 * listener persists every one of them, and the consumers (automation,
 * webhooks, notifications, analytics) read from that stream. Adding a consumer
 * therefore never requires touching the code that produces the event.
 */
class DomainServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Persist every domain event. Registered against the interface so any
        // event implementing the contract is captured without further wiring.
        Event::listen(DomainEventContract::class, [RecordDomainEvent::class, 'handle']);

        // Automation reads the same stream, and must be registered *after* the
        // recorder: the recorder hands the event the id of the row it wrote,
        // which automation cites on every run it creates. Registration order is
        // therefore load-bearing, not cosmetic.
        Event::listen(DomainEventContract::class, [RunAutomationForEvent::class, 'handle']);

        // Outbound webhooks read the same stream, and likewise after the
        // recorder: subscribers deduplicate on the stored event id, and the
        // delivery table's unique index uses it to make a redelivered job
        // harmless. Registered without any list of event classes, so adding an
        // event to the platform makes it deliverable without touching this.
        Event::listen(DomainEventContract::class, [SendEventToWebhooks::class, 'handle']);

        $this->registerCrossDomainListeners();
    }

    /**
     * Wires one domain's events to another domain's reactions.
     *
     * These listeners are the product's connective tissue, and they live here
     * rather than inside the domains so that neither side knows about the
     * other: the reservation service has no idea operations exist, and
     * operations does not reach into reservations.
     */
    private function registerCrossDomainListeners(): void
    {
        // Confirming, moving or cancelling a booking keeps its cleaning in
        // step.
        Event::listen(
            ReservationConfirmed::class,
            [ScheduleTurnoverForReservation::class, 'handleConfirmed'],
        );

        Event::listen(
            ReservationModified::class,
            [ScheduleTurnoverForReservation::class, 'handleModified'],
        );

        Event::listen(
            ReservationCancelled::class,
            [ScheduleTurnoverForReservation::class, 'handleCancelled'],
        );

        // Door codes follow the booking. Cancellation is the case that
        // matters: a guest whose booking was cancelled and whose code still
        // works can walk into a property that has been re-let, which is a
        // considerably worse outcome than any amount of missing revenue.
        Event::listen(
            ReservationCancelled::class,
            [ManageAccessCodesForReservation::class, 'handleCancelled'],
        );

        Event::listen(
            ReservationModified::class,
            [ManageAccessCodesForReservation::class, 'handleModified'],
        );

        // A website guest whose saved card refused an instalment is sent
        // their booking link to pay it themselves.
        Event::listen(PaymentFailed::class, AskGuestToPayBalance::class);

        // A website request whose booking staff confirm or cancel in Habitat
        // is accepted or declined the same way, with the guest's money.
        Event::listen(ReservationConfirmed::class, [AnswerRequestWhenStaffDecide::class, 'handleConfirmed']);
        Event::listen(ReservationCancelled::class, [AnswerRequestWhenStaffDecide::class, 'handleCancelled']);

        // Anything that changes what can be sold marks every channel the
        // listing is published to as needing a push. Synchronous but trivial —
        // a flag and a date window — so a slow OTA can never delay, or fail, a
        // guest's booking. The scheduler drains the flags.
        Event::listen(ReservationCreated::class, [MarkChannelsDirty::class, 'handleCreated']);
        Event::listen(ReservationConfirmed::class, [MarkChannelsDirty::class, 'handleConfirmed']);
        Event::listen(ReservationModified::class, [MarkChannelsDirty::class, 'handleModified']);
        Event::listen(ReservationCancelled::class, [MarkChannelsDirty::class, 'handleCancelled']);

        // ...and so does anything that changes what it *costs* or what stay is
        // allowed on it. These four were missing, and their absence meant only
        // inventory consumed by a booking ever reached a channel: a price, a
        // minimum stay, an arrival rule or a night closed by hand stayed
        // purely local, because nothing marked `rates_dirty` outside manual
        // mapping admin and `scopeDirty()` can only find mappings already
        // flagged.
        Event::listen(CalendarDaysChanged::class, [MarkChannelsDirty::class, 'handleCalendarDays']);
        Event::listen(CalendarBlockChanged::class, [MarkChannelsDirty::class, 'handleCalendarBlock']);
        Event::listen(RatePlanChanged::class, [MarkChannelsDirty::class, 'handleRatePlan']);
        Event::listen(PricingRuleChanged::class, [MarkChannelsDirty::class, 'handlePricingRule']);

        // A booking or a cancellation recomputes automatic prices for the
        // property, only where a person switched its pricing to Automatic:
        // last-minute decay stops at a night the moment it is booked.
        Event::listen(ReservationCreated::class, [RecomputePricingAfterBooking::class, 'handleCreated']);
        Event::listen(ReservationConfirmed::class, [RecomputePricingAfterBooking::class, 'handleConfirmed']);
        Event::listen(ReservationModified::class, [RecomputePricingAfterBooking::class, 'handleModified']);
        Event::listen(ReservationCancelled::class, [RecomputePricingAfterBooking::class, 'handleCancelled']);

        // An archived property stops being sent to its channels at all.
        Event::listen(PropertyArchived::class, [StopSellingArchivedProperty::class, 'handle']);

        // A property that nobody owns yet belongs to the client account holder.
        // One hook covers every way a property comes to exist — the API, a
        // Hostex import adopting a discovered listing, a manual adopt — so the
        // client sees it in their portal and the 10% agreement reaches it
        // without anybody remembering to add an ownership row.
        Event::listen(PropertyCreated::class, [AttachPropertyToClientAccount::class, 'handle']);

        $this->registerCleanerWiring();

        // Operations board (round 11): the property agents keep the board in
        // step with guest messages, bookings and cleans. Queued, after commit.
        RunOperationsBots::register($this->app['events']);
    }

    /**
     * Cleaners (round 9): a turnover becoming somebody's tells them, and a
     * membership changing keeps who cleans where true, whichever screen
     * changed it.
     */
    private function registerCleanerWiring(): void
    {
        Event::listen(TaskCreated::class, [NotifyAssignedCleaner::class, 'handleCreated']);
        Event::listen(TaskAssigned::class, [NotifyAssignedCleaner::class, 'handleAssigned']);

        // A cleaner invited by link takes up their profile and properties
        // when they join. Never allowed to stop somebody joining.
        Membership::created(static function (Membership $membership): void {
            try {
                app(CleanerAccounts::class)->claim($membership);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        // Switched off (here or on the team screen): their upcoming
        // turnovers go to the next cleaner or back to nobody. Never allowed
        // to stop somebody being switched off.
        Membership::updated(static function (Membership $membership): void {
            try {
                app(CleanerAssignments::class)->whenMembershipChanged($membership);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }
}
