<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Models\ReservationCharge;
use App\Domain\Reservations\Services\ReservationAdjustments;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Adjust reservation": the booked nightly rate with its working, a live
 * price for new dates, guests or a price, the adjustment saved as a draft or
 * proposed, and the guest told a change request is coming only once a person
 * confirmed the text.
 *
 * Channex has no host-initiated alteration, so nothing here places a change
 * on Airbnb: the screen links to the booking there and says Airbnb sends it.
 */
class ReservationAdjustmentTest extends TestCase
{
    use FakesChannexBooking;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChannexBooking();
    }

    public function test_the_screen_shows_the_booked_nightly_rate_with_its_working_and_the_airbnb_payout(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->getJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments')
            ->assertOk()
            ->assertJsonPath('data.booked.nightly_rate.formatted', '150.00')
            ->assertJsonPath('data.booked.nights', 4)
            ->assertJsonPath('data.booked.formula', '600.00 ÷ 4 nights = 150.00')
            ->assertJsonPath('data.booked.currency', 'EUR')
            ->assertJsonPath('data.channel.supported', true)
            ->assertJsonPath('data.channel.notice', ReservationAdjustments::AIRBNB_SENDS)
            ->assertJsonPath('data.channel.airbnb_url', 'https://www.airbnb.com/hosting/reservations/details/'.self::CODE)
            ->assertJsonPath('data.reservation.reference', self::CODE);
    }

    public function test_cleaning_and_fees_are_taken_off_before_the_nights_are_divided(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));

        // A cleaning fee and a pet fee on top of the nights.
        foreach ([['cleaning', 'Cleaning fee', 8000], ['pet', 'Pet fee', 2500]] as [$code, $label, $amount]) {
            ReservationCharge::query()->create([
                'organization_id' => $this->organization->getKey(),
                'reservation_id' => $reservation->getKey(),
                'kind' => ReservationCharge::KIND_FEE,
                'code' => $code,
                'label' => $label,
                'quantity' => 1,
                'unit_amount' => $amount,
                'amount' => $amount,
                'currency' => 'EUR',
            ]);
        }
        $reservation->refresh()->recalculateTotals();

        $this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments')
            ->assertOk()
            ->assertJsonPath('data.booked.total.formatted', '705.00')
            ->assertJsonPath('data.booked.cleaning.formatted', '80.00')
            ->assertJsonPath('data.booked.other_fees.formatted', '25.00')
            ->assertJsonPath('data.booked.formula', '(705.00 − 80.00 cleaning − 25.00 fees) ÷ 4 nights = 150.00');
    }

    public function test_the_preview_works_out_the_new_total_difference_and_nightly_rate(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $url = '/api/v1/reservations/'.$reservation->getKey().'/adjustments/preview';
        $in = $reservation->check_in_date->toDateString();

        // One more night at the booked rate.
        $this->actingAsUser($staff, $this->organization)
            ->postJson($url, ['check_in' => $in, 'check_out' => $reservation->check_out_date->addDay()->toDateString(), 'guests' => 3])
            ->assertOk()
            ->assertJsonPath('data.nights', 5)
            ->assertJsonPath('data.guests', 3)
            ->assertJsonPath('data.total.formatted', '750.00')
            ->assertJsonPath('data.difference.formatted', '150.00')
            ->assertJsonPath('data.nightly_rate.formatted', '150.00')
            ->assertJsonPath('data.price_basis', 'kept_rate');

        // A new total gives the nightly rate.
        $this->postJson($url, ['check_in' => $in, 'check_out' => $reservation->check_out_date->toDateString(), 'total' => '640.00'])
            ->assertOk()
            ->assertJsonPath('data.nightly_rate.formatted', '160.00')
            ->assertJsonPath('data.difference.formatted', '40.00')
            ->assertJsonPath('data.formula', '640.00 ÷ 4 nights = 160.00');

        // A new nightly rate gives the total.
        $this->postJson($url, ['check_in' => $in, 'check_out' => $reservation->check_out_date->toDateString(), 'nightly_rate' => '140'])
            ->assertOk()
            ->assertJsonPath('data.total.formatted', '560.00')
            ->assertJsonPath('data.difference.formatted', '-40.00');

        // Both at once, or check-out before check-in, is refused with a reason.
        $this->postJson($url, ['check_in' => $in, 'check_out' => $reservation->check_out_date->toDateString(), 'total' => '640', 'nightly_rate' => '140'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('total');
        $this->postJson($url, ['check_in' => $in, 'check_out' => $in])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('check_out');

        // Nothing was saved by any of it.
        $this->assertSame(0, ReservationAdjustment::query()->count());
    }

    public function test_an_adjustment_is_saved_as_proposed_or_draft_and_sends_nothing(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $base = '/api/v1/reservations/'.$reservation->getKey().'/adjustments';

        $id = $this->actingAsUser($staff, $this->organization)
            ->postJson($base, [
                'check_in' => $reservation->check_in_date->toDateString(),
                'check_out' => $reservation->check_out_date->addDays(2)->toDateString(),
                'guests' => 2,
                'note' => 'Guest asked for two more nights.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', ReservationAdjustment::PROPOSED)
            ->assertJsonPath('data.before.total.formatted', '600.00')
            ->assertJsonPath('data.proposed.total.formatted', '900.00')
            ->assertJsonPath('data.proposed.nights', 6)
            ->assertJsonPath('data.difference.formatted', '300.00')
            ->assertJsonPath('data.created_by', $staff->fullName())
            ->json('data.id');

        $adjustment = ReservationAdjustment::query()->findOrFail($id);
        $this->assertSame($reservation->getKey(), $adjustment->reservation_id);
        $this->assertStringContainsString('New total: EUR 900.00 (was EUR 600.00)', $this->getJson($base)->json('data.adjustments.0.courtesy_message'));
        $this->assertStringContainsString('Reservation: '.self::CODE, (string) $this->getJson($base)->json('data.adjustments.0.copy_text'));

        // A draft too, then withdrawn.
        $draft = $this->postJson($base, [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->toDateString(),
            'status' => 'draft',
            'total' => '550.00',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->patchJson($base.'/'.$draft, ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.resolved_by', $staff->fullName());
        $this->patchJson($base.'/'.$draft, ['status' => 'proposed'])->assertUnprocessable();

        // The booking itself is as it was, and nobody was written to.
        $this->assertSame(60000, (int) $reservation->fresh()->grand_total);
        $this->assertSame(0, Message::query()->count());
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), 'message_threads'));
    }

    public function test_the_guest_is_told_only_when_a_person_confirms_the_text_they_read(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $this->conversationFor($reservation);
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $base = '/api/v1/reservations/'.$reservation->getKey().'/adjustments';

        $id = $this->actingAsUser($staff, $this->organization)->postJson($base, [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDay()->toDateString(),
        ])->assertCreated()->json('data.id');

        // Without the dialog's confirmation, nothing goes.
        $this->postJson($base.'/'.$id.'/notify', ['body' => 'A change request is on its way.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirm');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), 'message_threads'));

        // With it, the text as the person left it goes into the thread.
        $this->postJson($base.'/'.$id.'/notify', ['body' => 'A change request is on its way: one more night.', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', ReservationAdjustment::GUEST_NOTIFIED)
            ->assertJsonPath('data.notified_by', $staff->fullName());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/message_threads/'.self::THREAD.'/messages')
            && $request->data() === ['message' => ['message' => 'A change request is on its way: one more night.']]);

        $adjustment = ReservationAdjustment::query()->findOrFail($id);
        $this->assertNotNull($adjustment->message_id);
        $this->assertSame($id, Message::query()->findOrFail($adjustment->message_id)->metadata['reservation_adjustment_id'] ?? null);

        // Once is enough.
        $this->postJson($base.'/'.$id.'/notify', ['body' => 'Again.', 'confirm' => true])->assertUnprocessable();
    }

    public function test_a_message_channex_refuses_leaves_the_adjustment_untold_with_the_reason(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $this->conversationFor($reservation);
        $this->messageAnswer = [422, ['errors' => ['code' => 'validation_error', 'title' => 'Thread is closed']]];
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $base = '/api/v1/reservations/'.$reservation->getKey().'/adjustments';

        $id = $this->actingAsUser($staff, $this->organization)->postJson($base, [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDay()->toDateString(),
        ])->json('data.id');

        $this->postJson($base.'/'.$id.'/notify', ['body' => 'A change request is on its way.', 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'The message could not be posted'));

        $adjustment = ReservationAdjustment::query()->findOrFail($id);
        $this->assertSame(ReservationAdjustment::PROPOSED, $adjustment->status);
        $this->assertNotNull($adjustment->last_error);
        $this->assertNull($adjustment->notified_at);
    }

    public function test_telling_the_guest_takes_the_permission_to_message_guests(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $this->conversationFor($reservation);
        $base = '/api/v1/reservations/'.$reservation->getKey().'/adjustments';

        $editor = $this->userWith(['reservations.view', 'reservations.update', 'messages.view']);
        $id = $this->actingAsUser($editor, $this->organization)->postJson($base, [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDay()->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->postJson($base.'/'.$id.'/notify', ['body' => 'A change request is on its way.', 'confirm' => true])->assertForbidden();

        // Somebody who may only look sees the screen but saves nothing.
        $viewer = $this->userWith(['reservations.view', 'messages.view', 'messages.send']);
        $this->actingAsUser($viewer, $this->organization)->getJson($base)->assertOk();
        $this->postJson($base.'/'.$id.'/notify', ['body' => 'A change request is on its way.', 'confirm' => true])->assertForbidden();
        $this->postJson($base, ['check_in' => $reservation->check_in_date->toDateString(), 'check_out' => $reservation->check_out_date->toDateString()])->assertForbidden();

        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_booking_not_from_airbnb_through_channex_keeps_the_draft_but_cannot_send(): void
    {
        $hostex = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'hostex',
            'name' => 'Hostex',
            'status' => ChannelAccount::STATUS_CONNECTED,
        ]);
        $reservation = $this->deliver($this->revision('rev-1'));
        $reservation->forceFill(['source' => 'hostex', 'channel_account_id' => $hostex->getKey()])->save();
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $base = '/api/v1/reservations/'.$reservation->getKey().'/adjustments';

        $this->actingAsUser($staff, $this->organization)->getJson($base)
            ->assertOk()
            ->assertJsonPath('data.channel.supported', false)
            ->assertJsonPath('data.channel.notice', ReservationAdjustments::NOT_SUPPORTED)
            ->assertJsonPath('data.channel.can_message_guest', false);

        $id = $this->postJson($base, [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->addDay()->toDateString(),
            'status' => 'draft',
        ])->assertCreated()->json('data.id');

        $this->postJson($base.'/'.$id.'/notify', ['body' => 'Hello', 'confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', ReservationAdjustments::NOT_SUPPORTED);

        // The revisions list says only what Habitat recorded is shown.
        $this->getJson('/api/v1/reservations/'.$reservation->getKey().'/revisions')
            ->assertOk()
            ->assertJsonPath('meta.backfill.status', 'unsupported');
    }

    public function test_an_airbnb_booking_without_its_confirmation_code_says_so_instead_of_linking(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $reservation->forceFill(['external_confirmation_code' => null, 'external_reservation_id' => 'inquiry:not-a-code'])->save();

        $this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->getJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments')
            ->assertOk()
            ->assertJsonPath('data.channel.airbnb_url', null)
            ->assertJsonPath('data.channel.airbnb_url_missing', fn (?string $text): bool => $text !== null && str_contains($text, 'not stored'));
    }

    public function test_an_adjustment_of_another_booking_is_not_found_here(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $id = $this->actingAsUser($staff, $this->organization)->postJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments', [
            'check_in' => $reservation->check_in_date->toDateString(),
            'check_out' => $reservation->check_out_date->toDateString(),
        ])->json('data.id');

        $other = $reservation->replicate(['confirmation_code', 'external_reservation_id', 'external_confirmation_code']);
        $other->forceFill([
            'confirmation_code' => 'HB-OTHER-1',
            'external_reservation_id' => 'OTHER-1',
            'check_in_date' => $reservation->check_in_date->addMonths(3),
            'check_out_date' => $reservation->check_out_date->addMonths(3),
        ])->save();

        $this->patchJson('/api/v1/reservations/'.$other->getKey().'/adjustments/'.$id, ['status' => 'cancelled'])->assertNotFound();
        $this->assertSame(ReservationAdjustment::PROPOSED, ReservationAdjustment::query()->findOrFail($id)->status);
    }

    public function test_a_cancelled_booking_cannot_be_adjusted(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $this->deliver($this->revision('rev-2', ['status' => 'cancelled']));

        $this->actingAsUser($this->createUser($this->organization), $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments', [
                'check_in' => $reservation->check_in_date->toDateString(),
                'check_out' => $reservation->check_out_date->toDateString(),
            ])
            ->assertUnprocessable();

        $this->assertSame(0, ReservationAdjustment::query()->count());
        $this->assertInstanceOf(Reservation::class, $reservation);
    }
}
