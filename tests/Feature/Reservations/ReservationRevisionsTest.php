<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A booking's history. The importer updates a booking in place, so each
 * change Channex sends is written down first: the old and new dates, guests,
 * total and nightly rate, when, and who or what changed it. Earlier changes
 * are read from Channex's revisions when the screen opens.
 */
class ReservationRevisionsTest extends TestCase
{
    use FakesChannexBooking;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChannexBooking();
    }

    public function test_a_modification_from_channex_is_written_down_before_the_booking_changes(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $before = [$reservation->check_in_date->toDateString(), $reservation->check_out_date->toDateString()];

        // The guest stays a night longer, at 160.00 a night, three of them.
        $this->deliver($this->revision('rev-2', [
            'status' => 'modified',
            'arrival_date' => $before[0],
            'departure_date' => $reservation->check_out_date->addDay()->toDateString(),
            'nightly' => '160.00',
            'occupancy' => ['adults' => 2, 'children' => 1],
        ]));

        $revision = ReservationRevision::query()->sole();
        $this->assertSame('channex', $revision->source);
        $this->assertSame('rev-2', $revision->external_revision_id);
        $this->assertSame(self::BOOKING, $revision->external_booking_id);
        $this->assertSame(ReservationRevision::MODIFIED, $revision->kind);
        $this->assertSame($before, [$revision->old_check_in->toDateString(), $revision->old_check_out->toDateString()]);
        $this->assertSame(2, $revision->old_guests);
        $this->assertSame(60000, $revision->old_total);
        $this->assertSame(15000, $revision->old_nightly_rate);
        $this->assertSame($reservation->check_out_date->addDay()->toDateString(), $revision->new_check_out->toDateString());
        $this->assertSame(3, $revision->new_guests);
        $this->assertSame(80000, $revision->new_total);
        $this->assertSame(16000, $revision->new_nightly_rate);
        $this->assertSame(71000, $revision->payout);
        $this->assertSame('Airbnb, through Channex', $revision->changed_by);

        // And the booking moved, as it always did.
        $this->assertSame($revision->new_check_out->toDateString(), $reservation->fresh()->check_out_date->toDateString());
        $this->assertSame(self::BOOKING, $reservation->fresh()->source_metadata['channex_booking_id'] ?? null);

        // The same revision delivered again is not a second change.
        $this->deliver($this->revision('rev-2', [
            'status' => 'modified',
            'arrival_date' => $before[0],
            'departure_date' => $reservation->check_out_date->addDay()->toDateString(),
            'nightly' => '160.00',
            'occupancy' => ['adults' => 2, 'children' => 1],
        ]));
        $this->assertSame(1, ReservationRevision::query()->count());
    }

    public function test_a_redelivery_that_changes_nothing_writes_nothing(): void
    {
        $this->deliver($this->revision('rev-1'));
        $this->deliver($this->revision('rev-1b'));

        $this->assertSame(0, ReservationRevision::query()->count());
    }

    public function test_a_change_staff_proposed_is_marked_as_carried_out_when_channex_brings_it(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $newOut = $reservation->check_out_date->addDays(2)->toDateString();

        $id = $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments', [
                'check_in' => $reservation->check_in_date->toDateString(),
                'check_out' => $newOut,
            ])->assertCreated()->json('data.id');

        $this->deliver($this->revision('rev-2', ['status' => 'modified', 'arrival_date' => $reservation->check_in_date->toDateString(), 'departure_date' => $newOut]));

        $adjustment = ReservationAdjustment::query()->findOrFail($id);
        $revision = ReservationRevision::query()->sole();
        $this->assertSame(ReservationAdjustment::ACCEPTED, $adjustment->status);
        $this->assertSame($adjustment->getKey(), $revision->adjustment_id);
        $this->assertSame('Airbnb, through Channex: the change proposed in Habitat by '.$staff->fullName(), $revision->changed_by);
    }

    public function test_opening_the_history_reads_the_bookings_earlier_revisions_from_channex_once(): void
    {
        $reservation = $this->deliver($this->revision('rev-1', ['inserted_at' => now()->subDays(3)->utc()->format('Y-m-d\TH:i:s.u')]));
        $this->deliver($this->revision('rev-2', [
            'status' => 'modified',
            'arrival_date' => $reservation->check_in_date->toDateString(),
            'departure_date' => $reservation->check_out_date->addDay()->toDateString(),
            'inserted_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s.u'),
        ]));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $url = '/api/v1/reservations/'.$reservation->getKey().'/revisions';

        $response = $this->actingAsUser($staff, $this->organization)->getJson($url)->assertOk();

        // The booking as first made is read from Channex; the change recorded
        // on import is not read twice.
        $response->assertJsonPath('meta.backfill.status', 'read')
            ->assertJsonPath('meta.backfill.added', 1)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kind', ReservationRevision::MODIFIED)
            ->assertJsonPath('data.0.old.nights', 4)
            ->assertJsonPath('data.0.new.nights', 5)
            ->assertJsonPath('data.0.new.nightly_rate.formatted', '150.00')
            ->assertJsonPath('data.1.kind', ReservationRevision::BOOKED)
            ->assertJsonPath('data.1.changed_by', 'Booked on Airbnb, through Channex')
            ->assertJsonPath('data.1.new.total.formatted', '600.00');

        Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), 'booking_revisions?')
            && str_contains(urldecode($request->url()), 'filter[booking_id]='.self::BOOKING));

        // Opened again within minutes: Channex is not asked again.
        $asked = count(Http::recorded(fn (Request $request): bool => str_contains(urldecode($request->url()), 'filter[booking_id]=')));
        $this->getJson($url)->assertOk()->assertJsonPath('meta.backfill.status', 'recent')->assertJsonCount(2, 'data');
        $this->assertSame($asked, count(Http::recorded(fn (Request $request): bool => str_contains(urldecode($request->url()), 'filter[booking_id]='))));

        // The payout is the latest revision's total less Airbnb's commission.
        $this->getJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments')
            ->assertOk()
            ->assertJsonPath('data.booked.payout.formatted', '660.00');
    }

    public function test_the_history_includes_habitat_adjustments_marked_as_such(): void
    {
        $reservation = $this->deliver($this->revision('rev-1', ['inserted_at' => now()->subDays(2)->utc()->format('Y-m-d\TH:i:s.u')]));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($staff, $this->organization)
            ->postJson('/api/v1/reservations/'.$reservation->getKey().'/adjustments', [
                'check_in' => $reservation->check_in_date->toDateString(),
                'check_out' => $reservation->check_out_date->toDateString(),
                'total' => '640.00',
            ])->assertCreated();

        $this->getJson('/api/v1/reservations/'.$reservation->getKey().'/revisions')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'adjustment')
            ->assertJsonPath('data.0.source', 'habitat')
            ->assertJsonPath('data.0.changed_by', $staff->fullName())
            ->assertJsonPath('data.0.new.nightly_rate.formatted', '160.00')
            ->assertJsonPath('data.0.nightly_basis', 'Worked out from the new total.')
            ->assertJsonPath('data.1.type', 'revision')
            ->assertJsonPath('data.1.kind', ReservationRevision::BOOKED);
    }

    public function test_when_channex_cannot_be_read_what_habitat_recorded_is_shown_and_it_is_tried_again(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));
        $staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->revisionsFailWith = 503;

        $this->actingAsUser($staff, $this->organization)
            ->getJson('/api/v1/reservations/'.$reservation->getKey().'/revisions')
            ->assertOk()
            ->assertJsonPath('meta.backfill.status', 'failed')
            ->assertJsonCount(0, 'data');

        // Not held back by the failure: the next opening asks again.
        $this->revisionsFailWith = null;
        $this->getJson('/api/v1/reservations/'.$reservation->getKey().'/revisions')
            ->assertOk()
            ->assertJsonPath('meta.backfill.status', 'read')
            ->assertJsonCount(1, 'data');
    }
}
