<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Operations\Models\Team;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\ReservationRevision;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * Today's turnovers: the cleaner's morning, one card per departure.
 *
 * What matters is that "today" is each property's own day, that the card
 * says what is unusual about this turnover (a late checkout, a guest arriving
 * the same afternoon, a booking that changed this morning), that nothing about
 * how to reach a guest or what they paid reaches the cleaner, and that a
 * cleaner sees only the work they were given.
 */
class TodayTurnoversTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $cleaner;

    protected function setUp(): void
    {
        parent::setUp();

        // Noon in Lisbon on the 12th is already 01:00 on the 13th in Auckland.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $this->cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
    }

    public function test_today_is_each_propertys_own_day(): void
    {
        $lisbon = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $auckland = $this->propertyIn($this->organization, 'Pacific/Auckland', ['name' => 'Harbour Studio']);

        $lisbonToday = $this->stay($lisbon, '2026-12-09', '2026-12-12');
        $aucklandToday = $this->stay($auckland, '2026-12-10', '2026-12-13');
        $aucklandYesterday = $this->stay($auckland, '2026-12-08', '2026-12-12');

        $response = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('departure.reservation_id')->all();

        $this->assertEqualsCanonicalizing([$lisbonToday->getKey(), $aucklandToday->getKey()], $ids);
        $this->assertEqualsCanonicalizing(['2026-12-12', '2026-12-13'], $response->json('meta.dates'));

        // A named day is that calendar date everywhere.
        $named = $this->getJson('/api/v1/operations/turnovers?date=2026-12-12')->assertOk();

        $this->assertEqualsCanonicalizing(
            [$lisbonToday->getKey(), $aucklandYesterday->getKey()],
            collect($named->json('data'))->pluck('departure.reservation_id')->all(),
        );

        // Tomorrow, from each property's own today.
        $tomorrow = $this->getJson('/api/v1/operations/turnovers?offset=1')->assertOk();
        $this->assertEqualsCanonicalizing(['2026-12-13', '2026-12-14'], $tomorrow->json('meta.dates'));
        $this->assertSame([], collect($tomorrow->json('data'))->pluck('departure.reservation_id')->all());

        $card = collect($response->json('data'))->firstWhere('departure.reservation_id', $aucklandToday->getKey());
        $this->assertSame('2026-12-13', $card['date']);
        $this->assertSame('Pacific/Auckland', $card['timezone']);
        $this->assertSame('Harbour Studio', $card['property']['name']);
    }

    public function test_it_flags_a_late_checkout_an_early_check_in_and_a_same_day_arrival(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $today = $this->localDate($property);

        $leaving = $this->stay($property, '2026-12-09', $today, ['check_out_time' => '13:00', 'adults' => 3]);
        $arriving = $this->stay($property, $today, '2026-12-16', ['check_in_time' => '14:00', 'adults' => 2, 'children' => 1]);
        $this->turnoverFor($leaving);

        $card = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk()
            ->json('data.0');

        $this->assertSame('Sam', $card['departure']['guest_first_name']);
        $this->assertSame(3, $card['departure']['guests']);
        $this->assertTrue($card['departure']['late_checkout']);
        $this->assertSame(
            $property->localDateTime($today, '13:00')->toIso8601String(),
            $card['departure']['at'],
        );

        $this->assertSame($arriving->getKey(), $card['next_arrival']['reservation_id']);
        $this->assertTrue($card['next_arrival']['same_day']);
        $this->assertTrue($card['next_arrival']['early_check_in']);
        $this->assertSame(3, $card['next_arrival']['guests']);
        $this->assertSame(4, $card['next_arrival']['nights']);

        // 13:00 to 14:00 is an hour, against a two-hour clean: too tight.
        $this->assertSame(60, $card['window']['minutes']);
        $this->assertSame(120, $card['window']['estimated_minutes']);
        $this->assertTrue($card['window']['too_short']);

        $this->assertSame('cleaning', $card['task']['kind']);
        $this->assertSame(120, $card['task']['estimated_minutes']);
    }

    public function test_an_ordinary_turnover_raises_no_flags(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $today = $this->localDate($property);

        $this->stay($property, '2026-12-09', $today);
        $this->stay($property, $this->localDate($property, 2), $this->localDate($property, 5));

        $card = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk()
            ->json('data.0');

        $this->assertFalse($card['departure']['late_checkout']);
        $this->assertFalse($card['next_arrival']['same_day']);
        $this->assertFalse($card['next_arrival']['early_check_in']);
        $this->assertFalse($card['window']['too_short']);
        // Nobody has made a clean for it yet; staff see the departure anyway.
        $this->assertNull($card['task']);
    }

    public function test_a_change_recorded_today_is_on_the_card(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $today = $this->localDate($property);

        $leaving = $this->stay($property, '2026-12-09', $today);
        $changedAt = $property->localDateTime($today, '09:14');

        ReservationRevision::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $leaving->getKey(),
            'source' => 'channex',
            'external_revision_id' => 'rev-extension',
            'kind' => ReservationRevision::MODIFIED,
            'changed_at' => $changedAt,
            'currency' => 'EUR',
            'old_check_in' => '2026-12-09',
            'old_check_out' => CarbonImmutable::parse($today)->subDay()->toDateString(),
            'new_check_in' => '2026-12-09',
            'new_check_out' => $today,
        ]);

        // A change long ago is history, not news.
        ReservationRevision::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $leaving->getKey(),
            'source' => 'channex',
            'external_revision_id' => 'rev-old',
            'kind' => ReservationRevision::MODIFIED,
            'changed_at' => now()->subDays(20),
            'currency' => 'EUR',
            'old_guests' => 1,
            'new_guests' => 2,
        ]);

        $changes = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk()
            ->json('data.0.changes');

        $this->assertCount(1, $changes);
        $this->assertSame('Extended by 1 night', $changes[0]['summary']);
        $this->assertSame('departure', $changes[0]['which']);
        $this->assertTrue($changes[0]['today']);
        $this->assertSame($changedAt->toIso8601String(), $changes[0]['changed_at']);
    }

    public function test_notes_carry_what_housekeeping_needs_and_no_contact_or_payment_details(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $today = $this->localDate($property);

        $this->stay($property, '2026-12-09', $today);
        $this->stay($property, $today, '2026-12-15', [
            'pets' => 1,
            'infants' => 1,
            'guest_notes' => 'Travelling with our dog. Call me on +351 912 345 678 or write to sam.rivers@example.test. We would love a cot please.',
            'internal_notes' => "Paid by card ending 4242, balance settled.\nPut an extra bed in the living room.",
        ]);

        $response = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk();

        $notes = collect($response->json('data.0.notes'));
        $kinds = $notes->pluck('kind')->all();

        $this->assertContains('pets', $kinds);
        $this->assertContains('cot', $kinds);
        $this->assertContains('extra_bed', $kinds);

        $text = $notes->where('kind', 'note')->pluck('text')->implode(' ');
        $this->assertStringContainsString('dog', $text);
        $this->assertStringContainsString('extra bed', $text);

        // Nothing anywhere in the answer reaches the guest or says what they paid.
        $body = $response->getContent();
        foreach (['912', '345 678', '@example.test', 'sam.rivers', 'Rivers', '4242', 'card ending', 'Paid by'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "The turnover list leaked \"{$forbidden}\".");
        }
    }

    public function test_a_cleaner_sees_only_the_turnovers_given_to_them_or_their_crew(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $today = $this->localDate($property);
        $tasks = $this->app->make(TaskService::class);
        $crewProperty = $this->propertyIn($this->organization, 'Europe/Lisbon');

        $theirs = $this->stay($property, '2026-12-09', $today);
        $tasks->assign($this->turnoverFor($theirs), $this->cleaner->getKey());

        $someoneElses = $this->stay($this->propertyIn($this->organization, 'Europe/Lisbon'), '2026-12-09', $today);
        $tasks->assign($this->turnoverFor($someoneElses), $this->manager->getKey());

        // No clean made for it at all.
        $this->stay($this->propertyIn($this->organization, 'Europe/Lisbon'), '2026-12-10', $today);

        $team = Team::query()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Housekeeping']);
        $team->members()->attach($this->membershipOf($this->cleaner, $this->organization)->getKey());
        $crews = $this->stay($crewProperty, '2026-12-08', $today);
        $tasks->assign($this->turnoverFor($crews), null, $team->getKey());

        $seen = $this->actingAsUser($this->cleaner, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$theirs->getKey(), $crews->getKey()],
            collect($seen->json('data'))->pluck('departure.reservation_id')->all(),
        );
        $this->assertFalse($seen->json('meta.sees_all'));

        // Staff with the whole board see all four, the clean-less one included.
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.sees_all', true);
    }

    public function test_a_member_limited_to_some_properties_sees_only_theirs(): void
    {
        $mine = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $other = $this->propertyIn($this->organization, 'Europe/Lisbon');

        $visible = $this->stay($mine, '2026-12-09', $this->localDate($mine));
        $this->stay($other, '2026-12-09', $this->localDate($other));

        $limited = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($mine->getKey());

        $response = $this->actingAsUser($limited, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertOk();

        $this->assertSame(
            [$visible->getKey()],
            collect($response->json('data'))->pluck('departure.reservation_id')->all(),
        );
    }

    public function test_someone_without_task_permissions_is_refused(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $this->actingAsUser($agent, $this->organization)
            ->getJson('/api/v1/operations/turnovers')
            ->assertForbidden();
    }

    public function test_the_number_of_queries_does_not_grow_with_the_turnovers(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/operations/turnovers')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->busyProperty('Europe/Lisbon');
        $this->busyProperty('Pacific/Auckland');
        // The first call also reads this person's permissions into the cache.
        $count();
        $few = $count();

        for ($i = 0; $i < 4; $i++) {
            $this->busyProperty($i % 2 === 0 ? 'Europe/Lisbon' : 'America/Los_Angeles');
        }
        $many = $count();

        $this->assertSame($few, $many, 'Each turnover added queries to the list.');
    }

    public function test_a_bad_date_is_refused(): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers?date=12/12/2026')
            ->assertUnprocessable();
    }

    private function busyProperty(string $timezone): Property
    {
        $property = $this->propertyIn($this->organization, $timezone);
        $today = $this->localDate($property);

        $leaving = $this->stay($property, CarbonImmutable::parse($today)->subDays(3)->toDateString(), $today, ['pets' => 1, 'guest_notes' => 'Late arrival.']);
        $this->stay($property, $today, CarbonImmutable::parse($today)->addDays(2)->toDateString());
        $task = $this->turnoverFor($leaving);
        $this->app->make(TaskService::class)->assign($task, $this->cleaner->getKey());
        $this->app->make(TaskService::class)->attachChecklistItems($task, [['label' => 'Strip the beds']]);

        ReservationRevision::query()->create([
            'organization_id' => $this->organization->getKey(),
            'reservation_id' => $leaving->getKey(),
            'source' => 'channex',
            'external_revision_id' => 'rev-'.$leaving->getKey(),
            'kind' => ReservationRevision::MODIFIED,
            'changed_at' => now()->subHour(),
            'currency' => 'EUR',
            'old_guests' => 1,
            'new_guests' => 2,
        ]);

        return $property;
    }
}
