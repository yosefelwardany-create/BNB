<?php

declare(strict_types=1);

namespace Tests\Feature\Guests;

use App\Domain\Guests\Models\Guest;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Each guest on the list carries the properties they stayed at or wrote to,
 * so the Guests screen can put each property's agent beside them.
 *
 * Read for the whole page at once: the list costs the same with one guest as
 * with a page of them. Bookings count for anybody who may see guests; threads
 * only for somebody who may read messages; and a person kept to some
 * properties hears only about those. Every name here is made up.
 */
class GuestListPropertiesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    /** @var list<Property> */
    private array $properties = [];

    private int $stays = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        foreach (range(1, 3) as $ignored) {
            $this->properties[] = Property::factory()->active()->create([
                'organization_id' => $this->organization->getKey(),
                'currency' => 'EUR',
            ]);
        }
    }

    public function test_each_guest_carries_the_properties_they_stayed_at_or_wrote_to(): void
    {
        [$first, $second, $third] = $this->properties;

        $marta = $this->guest('Marta');
        $this->stay($marta, $first);
        $this->stay($marta, $first);
        $this->thread($marta, $second);

        $rui = $this->guest('Rui');
        $this->thread($rui, $third);

        $quiet = $this->guest('Ines');

        $rows = collect($this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/guests')
            ->assertOk()
            ->json('data'))
            ->keyBy('id');

        $this->assertEqualsCanonicalizing([$first->getKey(), $second->getKey()], $rows[$marta->getKey()]['property_ids']);
        $this->assertSame([$third->getKey()], $rows[$rui->getKey()]['property_ids']);
        $this->assertSame([], $rows[$quiet->getKey()]['property_ids']);
    }

    public function test_threads_count_only_for_somebody_who_may_read_messages(): void
    {
        [$first, $second] = $this->properties;

        $marta = $this->guest('Marta');
        $this->stay($marta, $first);
        $this->thread($marta, $second);

        // An accountant sees guests and bookings, not guest threads.
        $accountant = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $row = collect($this->actingAsUser($accountant, $this->organization)->getJson('/api/v1/guests')->assertOk()->json('data'))
            ->firstWhere('id', $marta->getKey());

        $this->assertSame([$first->getKey()], $row['property_ids']);
    }

    public function test_somebody_kept_to_some_properties_hears_only_about_those(): void
    {
        [$first, $second] = $this->properties;

        $marta = $this->guest('Marta');
        $this->stay($marta, $first);
        $this->stay($marta, $second);
        $this->thread($marta, $second);

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $manager->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($first->getKey());
        $this->app->make(AccessControl::class)->flushMemo();

        $row = collect($this->actingAsUser($manager, $this->organization)->getJson('/api/v1/guests')->assertOk()->json('data'))
            ->firstWhere('id', $marta->getKey());

        $this->assertSame([$first->getKey()], $row['property_ids']);
    }

    public function test_the_list_costs_the_same_however_many_guests_it_shows(): void
    {
        [$first, $second, $third] = $this->properties;

        $ana = $this->guest('Ana');
        $this->stay($ana, $first);
        $this->thread($ana, $second);

        // Warm up anything cached once per process (permissions, settings).
        $this->actingAsUser($this->admin, $this->organization)->getJson('/api/v1/guests')->assertOk();
        $one = $this->queriesDuring(fn () => $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/guests')
            ->assertOk()
            ->assertJsonCount(1, 'data'));

        foreach (['Ben', 'Cy', 'Dee', 'Eve', 'Fay'] as $index => $name) {
            $guest = $this->guest($name);
            $this->stay($guest, $this->properties[$index % 3]);
            $this->stay($guest, $third);
            $this->thread($guest, $this->properties[($index + 1) % 3]);
        }

        $six = $this->queriesDuring(fn () => $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/guests')
            ->assertOk()
            ->assertJsonCount(6, 'data'));

        $this->assertSame(count($one), count($six), implode("\n", array_diff($six, $one)) ?: implode("\n", $six));
    }

    // ------------------------------------------------------------------

    private function guest(string $name): Guest
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => $name,
            'last_name' => 'Example',
            'email' => Str::lower($name).'-'.Str::lower(Str::random(6)).'@example.com',
        ]);
        // As a guest made by a booking has it, so the list reads no account.
        $guest->forceFill(['lifetime_value_currency' => 'EUR'])->save();

        return $guest;
    }

    private function stay(Guest $guest, Property $property): Reservation
    {
        $listing = Listing::query()->where('property_id', $property->getKey())->first()
            ?? Listing::factory()->published()->create([
                'organization_id' => $this->organization->getKey(),
                'property_id' => $property->getKey(),
                'currency' => 'EUR',
            ]);

        $checkIn = now()->startOfDay()->addDays(10 + 5 * $this->stays++);

        return Reservation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'listing_id' => $listing->getKey(),
            'guest_id' => $guest->getKey(),
            'source' => 'direct',
            'confirmation_code' => 'T-'.Str::upper(Str::random(8)),
            'status' => 'confirmed',
            'check_in_date' => $checkIn->toDateString(),
            'check_out_date' => $checkIn->copy()->addDays(3)->toDateString(),
            'nights' => 3,
            'adults' => 2,
            'currency' => 'EUR',
        ]);
    }

    private function thread(Guest $guest, Property $property): Conversation
    {
        $conversation = (new Conversation)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'guest_id' => $guest->getKey(),
            'channel' => 'hostex',
            'participant_type' => 'guest',
            'subject' => $guest->first_name,
            'status' => 'open',
            'last_message_at' => now()->subHour(),
        ]);
        $conversation->save();

        return $conversation;
    }

    /** @return list<string> */
    private function queriesDuring(callable $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $callback();
        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        return $sql;
    }
}
