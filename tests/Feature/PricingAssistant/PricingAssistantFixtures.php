<?php

declare(strict_types=1);

namespace Tests\Feature\PricingAssistant;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A property with a year of bookings for the pricing bot to read, on a fixed
 * Monday, with a channel connection so that changes can be seen reaching
 * the channels exactly as a hand edit's do.
 */
trait PricingAssistantFixtures
{
    protected Organization $organization;

    protected User $manager;

    protected Property $property;

    protected Listing $listing;

    protected ChannelListing $mapping;

    protected function setUpPricingAssistant(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        // A real queue, faked per test, so the channel push is seen being asked for.
        config(['queue.default' => 'database', 'pms.channels.push_delay_seconds' => 5, 'pms.providers.ai' => 'echo']);

        $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        [$this->property, $this->listing] = $this->pricedProperty('Harbour Flat');
        $this->mapping = $this->mappingFor($this->listing);
    }

    /**
     * @return array{0: Property, 1: Listing}
     */
    protected function pricedProperty(string $name, int $minimumNights = 2, ?Organization $organization = null): array
    {
        $organization ??= $this->organization;

        $property = Property::factory()->active()->inTimezone('UTC', 'EUR')->create([
            'organization_id' => $organization->getKey(),
            'name' => $name,
            'internal_name' => null,
            'base_rate' => 10000,
            'cleaning_fee' => 0,
            'max_occupancy' => 4,
        ]);
        $property->forceFill(['activated_at' => CarbonImmutable::parse('2025-01-01 00:00:00', 'UTC')])->save();

        $listing = Listing::factory()->published()->create([
            'organization_id' => $organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'minimum_nights' => $minimumNights,
        ]);

        return [$property->fresh(), $listing->fresh()];
    }

    /**
     * Ten months of bookings: most weekends, late-booked Monday stays every
     * other week (booked `$lateLead` days ahead) and some midweek ones; then,
     * ahead, a one-night gap shut in by two bookings, and the next ten
     * nights still open.
     */
    protected function bookHistory(?Listing $listing = null, int $lateLead = 2): void
    {
        $listing ??= $this->listing;
        $today = CarbonImmutable::parse('2026-03-02');

        for ($week = 1; $week <= 43; $week++) {
            $monday = $today->subWeeks($week);

            if ($week % 5 !== 0) {
                $this->stay($listing, $monday->addDays(4), 2, 21);
            }

            if ($week % 2 === 0) {
                $this->stay($listing, $monday, 2, $lateLead);
            }

            if ($week % 3 === 0) {
                $this->stay($listing, $monday->addDays(2), 2, 12);
            }
        }

        // Ahead: Thu 12 to Sun 15 Mar, then Mon 16 Mar onwards, leave the
        // night of Sun 15 Mar alone between them.
        $this->stay($listing, $today->addDays(10), 3, 20);
        $this->stay($listing, $today->addDays(14), 4, 15);
        $this->stay($listing, $today->addDays(25), 3, 30);
    }

    /**
     * A booking written straight to the tables, as an import would: the
     * reservation and its nights at the given rate.
     */
    protected function stay(Listing $listing, CarbonImmutable $checkIn, int $nights, ?int $lead, int $rate = 10000, string $status = 'confirmed'): string
    {
        $id = (string) Str::ulid();
        $now = CarbonImmutable::now();

        DB::table('reservations')->insert([
            'id' => $id,
            'organization_id' => $listing->organization_id,
            'confirmation_code' => 'PB'.strtoupper(Str::random(8)),
            'property_id' => $listing->property_id,
            'listing_id' => $listing->getKey(),
            'status' => $checkIn->addDays($nights)->lessThan($now) ? 'checked_out' : $status,
            'source' => 'direct',
            'check_in_date' => $checkIn->toDateString(),
            'check_out_date' => $checkIn->addDays($nights)->toDateString(),
            'nights' => $nights,
            'adults' => 2,
            'currency' => 'EUR',
            'accommodation_total' => $rate * $nights,
            'grand_total' => $rate * $nights,
            'booked_at' => $lead === null ? null : $checkIn->subDays($lead)->setTime(12, 0),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        for ($i = 0; $i < $nights; $i++) {
            DB::table('reservation_nights')->insert([
                'id' => (string) Str::ulid(),
                'organization_id' => $listing->organization_id,
                'reservation_id' => $id,
                'stay_date' => $checkIn->addDays($i)->toDateString(),
                'rate_amount' => $rate,
                'currency' => 'EUR',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $id;
    }

    protected function mappingFor(Listing $listing): ChannelListing
    {
        $account = ChannelAccount::query()->create([
            'organization_id' => $listing->organization_id,
            'channel' => 'channex',
            'name' => 'Channex test',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['api_key' => 'test-key'],
            'sync_availability' => true,
            'sync_rates' => true,
        ]);

        return ChannelListing::query()->create([
            'organization_id' => $listing->organization_id,
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $listing->property_id,
            'external_listing_id' => 'aaaa0000-0000-4000-8000-000000000077',
            'external_name' => 'Test room',
            'is_active' => true,
            'metadata' => ['channex' => [
                'property_id' => 'cccc0000-0000-4000-8000-000000000077',
                'rate_plan_id' => 'bbbb0000-0000-4000-8000-000000000077',
            ]],
        ]);
    }

    /**
     * Ask for suggestions as the manager; the run's response data.
     *
     * @return array<string, mixed>
     */
    protected function suggest(?User $user = null, ?array $propertyIds = null): array
    {
        return $this->actingAsUser($user ?? $this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/suggestions', ['property_ids' => $propertyIds ?? [$this->property->getKey()]])
            ->assertOk()
            ->json('data');
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>|null
     */
    protected function firstOfKind(array $run, string $kind): ?array
    {
        foreach ($run['suggestions'] as $suggestion) {
            if ($suggestion['kind'] === $kind) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * Accept these suggestions of a run.
     *
     * @param  array<string, mixed>  $run
     * @param  list<string>  $ids
     */
    protected function accept(array $run, array $ids, ?User $user = null): TestResponse
    {
        return $this->actingAsUser($user ?? $this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/batches', ['run_id' => $run['run_id'], 'suggestion_ids' => $ids]);
    }

    protected function undo(string $batchId, bool $force = false, ?User $user = null): TestResponse
    {
        return $this->actingAsUser($user ?? $this->manager, $this->organization)
            ->postJson("/api/v1/pricing/assistant/batches/{$batchId}/undo", ['force' => $force]);
    }

    /**
     * A person changing nights by hand, through the calendar's endpoint the
     * Pricing page uses too.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function byHand(string $from, string $to, array $attributes): void
    {
        $this->actingAsUser($this->manager, $this->organization)
            ->patchJson("/api/v1/calendar/listings/{$this->listing->getKey()}/days", ['from' => $from, 'to' => $to] + $attributes)
            ->assertOk();
    }

    /**
     * One night as the Pricing page's table shows it.
     *
     * @return array<string, mixed>
     */
    protected function pricingPageNight(string $date): array
    {
        $nights = $this->actingAsUser($this->manager, $this->organization)
            ->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")
            ->assertOk()
            ->json('data.nights');

        return collect($nights)->firstWhere('date', $date);
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(array $permissions): User
    {
        $role = Role::query()->create([
            'organization_id' => $this->organization->getKey(),
            'slug' => 'test-role-'.Str::lower(Str::random(8)),
            'name' => 'Test role',
        ]);

        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));

        $user = $this->createUser($this->organization, [$role->slug]);
        $this->app->make(AccessControl::class)->flushMemo();

        return $user->fresh();
    }

    /**
     * @return array{rate_override: int|null, minimum_nights: int|null}|null
     */
    protected function night(string $date, ?Listing $listing = null): ?array
    {
        $day = CalendarDay::query()
            ->where('listing_id', ($listing ?? $this->listing)->getKey())
            ->whereDate('calendar_date', $date)
            ->first();

        return $day === null ? null : [
            'rate_override' => $day->rate_override === null ? null : (int) $day->rate_override,
            'minimum_nights' => $day->minimum_nights === null ? null : (int) $day->minimum_nights,
        ];
    }
}
