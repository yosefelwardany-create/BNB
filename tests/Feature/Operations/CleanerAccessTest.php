<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Properties\Models\Unit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\Permission;
use App\Domain\Users\Models\Role;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * What a cleaner's login can reach: their own turnovers, and nothing about
 * bookings, guests, money, messages, channels, owners or settings.
 *
 * Every name, code and number here is invented.
 */
class CleanerAccessTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    /** The cleaner role after this round, exactly. */
    private const CLEANER_PERMISSIONS = ['tasks.complete', 'tasks.update', 'tasks.view_own'];

    /** What the cleaner role held before, and no longer does. */
    private const DROPPED = ['calendar.view', 'documents.view', 'properties.view', 'units.view'];

    private Organization $organization;

    private User $rita;

    private User $joao;

    private Property $azul;

    private Property $verde;

    private Reservation $booking;

    private Task $mine;

    private Task $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC'));
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->joao = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Joao', 'last_name' => 'Pires']);

        $this->azul = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Azul']);
        $this->verde = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Verde']);
        $this->helper($this->azul, $this->rita);
        $this->helper($this->verde, $this->joao);

        $this->booking = $this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3));
        $this->mine = $this->turnoverFor($this->booking);
        $this->theirs = $this->turnoverFor($this->stay($this->verde, $this->localDate($this->verde, 1), $this->localDate($this->verde, 3)));

        $this->assertSame($this->rita->getKey(), $this->mine->assigned_to_id);
        $this->assertSame($this->joao->getKey(), $this->theirs->assigned_to_id);
    }

    public function test_the_cleaner_role_holds_only_its_own_turnover_work(): void
    {
        $this->assertSame(self::CLEANER_PERMISSIONS, $this->roleSlugs(RoleRegistry::CLEANER));

        $permissions = $this->actingAsUser($this->rita, $this->organization)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->json('permissions');

        sort($permissions);
        $this->assertSame(self::CLEANER_PERMISSIONS, $permissions);
    }

    public function test_a_cleaner_reaches_no_bookings_guests_messages_money_channels_owners_or_settings(): void
    {
        $this->actingAsUser($this->rita, $this->organization);

        $guest = $this->booking->guest_id;
        $somebody = (string) Str::ulid();
        $unit = Unit::query()->where('property_id', $this->azul->getKey())->value('id') ?? $somebody;

        $denied = [
            // Bookings and guests
            'reservations list' => ['GET', '/api/v1/reservations'],
            'reservation detail' => ['GET', "/api/v1/reservations/{$this->booking->getKey()}"],
            'reservation payments' => ['GET', "/api/v1/reservations/{$this->booking->getKey()}/payment-schedule"],
            'guests list' => ['GET', '/api/v1/guests'],
            'guest profile' => ['GET', "/api/v1/guests/{$guest}"],
            'reviews' => ['GET', '/api/v1/reviews'],
            'upsells' => ['GET', '/api/v1/upsells'],
            'quotes' => ['GET', '/api/v1/quotes'],
            // Inbox
            'inbox' => ['GET', '/api/v1/conversations'],
            'send a message' => ['POST', "/api/v1/conversations/{$somebody}/messages", ['body' => 'Hello']],
            'saved replies' => ['GET', '/api/v1/saved-replies'],
            'message templates' => ['GET', '/api/v1/message-templates'],
            // Money
            'payments' => ['GET', '/api/v1/payments'],
            'payment schedules' => ['GET', '/api/v1/payment-schedules'],
            'expenses' => ['GET', '/api/v1/expenses'],
            'owner payouts' => ['GET', '/api/v1/owner-payouts'],
            'owner statements' => ['GET', '/api/v1/owner-statements'],
            'hostex transactions' => ['GET', '/api/v1/hostex-transactions'],
            'exchange rates' => ['GET', '/api/v1/exchange-rates'],
            // Pricing and revenue
            'pricing' => ['GET', '/api/v1/pricing/properties'],
            'property pricing' => ['GET', "/api/v1/pricing/properties/{$this->azul->getKey()}"],
            'revenue' => ['GET', '/api/v1/revenue/by-property'],
            'pricing rules' => ['GET', '/api/v1/pricing-rules'],
            'rate plans' => ['GET', '/api/v1/rate-plans'],
            'fee rules' => ['GET', '/api/v1/fee-rules'],
            'promotions' => ['GET', '/api/v1/promotions'],
            // Calendar, with its nightly rates and guests
            'calendar' => ['GET', '/api/v1/calendar'],
            'currencies' => ['GET', '/api/v1/currencies'],
            // Settings, team, users
            'team' => ['GET', '/api/v1/team'],
            'team options' => ['GET', '/api/v1/team/options'],
            'teams' => ['GET', '/api/v1/teams'],
            'cleaner accounts' => ['GET', '/api/v1/operations/cleaners'],
            'cleaner options' => ['GET', '/api/v1/operations/cleaners/options'],
            'who cleans where' => ['GET', '/api/v1/operations/cleaners/assignments'],
            'api keys' => ['GET', '/api/v1/api-keys'],
            'webhooks' => ['GET', '/api/v1/webhook-endpoints'],
            'translation settings' => ['GET', '/api/v1/translation'],
            'automations' => ['GET', '/api/v1/automation/rules'],
            'vendors' => ['GET', '/api/v1/vendors'],
            // Channels and listings
            'channels' => ['GET', '/api/v1/channels'],
            'channel listings' => ['GET', '/api/v1/channel-listings'],
            'channel health' => ['GET', '/api/v1/channel-sync/health'],
            'listings' => ['GET', '/api/v1/listings'],
            // Owners
            'owners' => ['GET', '/api/v1/owners'],
            'ownership' => ['GET', "/api/v1/properties/{$this->azul->getKey()}/ownership"],
            'owner portal' => ['GET', '/api/v1/portal/owner/summary'],
            'owner portal money' => ['GET', '/api/v1/portal/owner/financials'],
            // Reports and dashboard money
            'reports' => ['GET', '/api/v1/reports'],
            'dashboard locations' => ['GET', '/api/v1/dashboard/locations'],
            // Properties: rates, fees, agent settings, helpers' numbers
            'properties' => ['GET', '/api/v1/properties'],
            'property detail' => ['GET', "/api/v1/properties/{$this->azul->getKey()}"],
            'property helpers' => ['GET', "/api/v1/properties/{$this->azul->getKey()}/helpers"],
            'property units' => ['GET', "/api/v1/properties/{$this->azul->getKey()}/units"],
            'unit' => ['GET', "/api/v1/units/{$unit}"],
            'guest agent' => ['GET', '/api/v1/agents'],
            'agent knowledge' => ['GET', "/api/v1/properties/{$this->azul->getKey()}/agent/knowledge"],
            'documents' => ['GET', '/api/v1/documents'],
            'portfolios' => ['GET', '/api/v1/portfolios'],
            // Somebody else's turnover, and running the operation
            'another cleaner\'s task' => ['GET', "/api/v1/tasks/{$this->theirs->getKey()}"],
            'reassigning' => ['POST', "/api/v1/tasks/{$this->mine->getKey()}/assign", ['assigned_to_id' => $this->joao->getKey()]],
            'editing a task' => ['PATCH', "/api/v1/tasks/{$this->mine->getKey()}", ['estimated_cost' => 1, 'property_id' => $this->verde->getKey()]],
            'assigning unassigned' => ['POST', '/api/v1/operations/cleaners/assign-unassigned'],
            'recurring tasks' => ['GET', '/api/v1/task-recurrences'],
        ];

        foreach ($denied as $label => $call) {
            $response = $this->json($call[0], $call[1], $call[2] ?? []);

            $this->assertContains(
                $response->status(),
                [403, 404],
                sprintf('A cleaner reached "%s" (%s %s): HTTP %d.', $label, $call[0], $call[1], $response->status()),
            );
        }

        // The PATCH changed nothing.
        $this->assertSame($this->azul->getKey(), $this->mine->fresh()->property_id);

        // Saying how bad an issue is stays theirs to do; with anything else
        // in the request, the whole edit is refused.
        $this->patchJson("/api/v1/tasks/{$this->mine->getKey()}", ['severity' => 'minor'])->assertOk();
        $this->patchJson("/api/v1/tasks/{$this->mine->getKey()}", ['severity' => 'major', 'due_at' => '2027-01-01 10:00:00'])->assertForbidden();
        $this->assertSame('minor', $this->mine->fresh()->severity);
    }

    public function test_the_dashboard_gives_a_cleaner_no_cards(): void
    {
        $summary = $this->actingAsUser($this->rita, $this->organization)
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->json('data');

        foreach (['stays', 'held_drafts', 'learning', 'reviews', 'channels', 'occupancy', 'pricing'] as $card) {
            $this->assertArrayHasKey($card, $summary);
            $this->assertNull($summary[$card], "The cleaner saw the {$card} card.");
        }
    }

    public function test_a_cleaners_task_list_is_their_own_work_and_nothing_else(): void
    {
        $unassigned = $this->turnoverFor($this->stay($this->verde, $this->localDate($this->verde, 5), $this->localDate($this->verde, 7)));
        $this->app->make(TaskService::class)->assign($unassigned, null);

        $ids = collect(
            $this->actingAsUser($this->rita, $this->organization)
                ->getJson('/api/v1/tasks?per_page=100')
                ->assertOk()
                ->json('data'),
        )->pluck('id')->all();

        $this->assertSame([$this->mine->getKey()], $ids);

        // Asking for somebody else's work by filter changes nothing.
        $filtered = $this->getJson('/api/v1/tasks?assigned_to_id='.$this->joao->getKey())->assertOk()->json('data');
        $this->assertSame([], $filtered);

        $this->getJson("/api/v1/tasks/{$this->mine->getKey()}")->assertOk();

        // Today's turnovers screen: theirs only.
        $turnovers = $this->getJson('/api/v1/operations/turnovers?offset=3')->assertOk()->json();
        $this->assertStringNotContainsString($this->theirs->getKey(), json_encode($turnovers));
    }

    public function test_nothing_a_cleaner_reads_carries_money_guest_contacts_messages_owners_or_channel_references(): void
    {
        $this->actingAsUser($this->rita, $this->organization);

        $payloads = [
            'tasks' => $this->getJson('/api/v1/tasks')->assertOk()->json(),
            'task' => $this->getJson("/api/v1/tasks/{$this->mine->getKey()}")->assertOk()->json(),
            'turnovers today' => $this->getJson('/api/v1/operations/turnovers')->assertOk()->json(),
            'turnovers on the day' => $this->getJson('/api/v1/operations/turnovers?offset=3')->assertOk()->json(),
            'notifications' => $this->getJson('/api/v1/notifications')->assertOk()->json(),
            'me' => $this->getJson('/api/v1/auth/me')->assertOk()->json(),
        ];

        $forbiddenKeys = [
            'payout', 'payouts', 'price', 'prices', 'pricing', 'rate', 'rates', 'nightly_rate', 'base_rate',
            'total', 'totals', 'total_amount', 'fee', 'fees', 'cleaning_fee', 'security_deposit', 'extra_guest_fee',
            'amount', 'currency', 'estimated_cost', 'actual_cost', 'billable_to', 'is_billed',
            'guest_email', 'guest_phone', 'guest_last_name', 'messages', 'thread', 'conversation',
            'owner', 'owners', 'owner_id', 'channel', 'channels', 'channel_reference', 'confirmation_code',
            'channex_id', 'external_id', 'ota_reference',
        ];

        $guest = $this->booking->guest;

        foreach ($payloads as $label => $payload) {
            // A list's paging block counts rows (`meta.total`): not money.
            foreach ($this->keysIn(array_diff_key($payload, ['meta' => true, 'links' => true])) as $key) {
                $this->assertNotContains($key, $forbiddenKeys, "The {$label} payload carries `{$key}`.");
            }

            $text = json_encode($payload);
            $this->assertStringNotContainsString($this->booking->confirmation_code, $text, "The {$label} payload names the booking code.");
            $this->assertStringNotContainsString($guest->email, $text, "The {$label} payload carries the guest's email.");
            $this->assertStringNotContainsString('912 345 678', $text, "The {$label} payload carries the guest's phone.");
            $this->assertStringNotContainsString('Rivers', $text, "The {$label} payload carries the guest's last name.");
        }

        // The job itself is all there.
        $task = $payloads['task']['data'];
        $this->assertSame('Casa Azul', $task['property']['name']);
        $this->assertSame('Europe/Lisbon', $task['property']['timezone']);
        $this->assertStringContainsString('Departure:', $task['description']);
    }

    public function test_syncing_permissions_takes_the_dropped_ones_off_existing_cleaners_and_nothing_else(): void
    {
        // An account set up before this round: the cleaner role still holds
        // what it used to, one cleaner was given documents by hand, and the
        // account made a role of its own that shows properties.
        $cleaner = $this->systemRole(RoleRegistry::CLEANER);
        $cleaner->permissions()->syncWithoutDetaching($this->permissionIds(self::DROPPED));

        $documents = $this->permissionIds(['documents.view']);
        $this->membershipOf($this->joao, $this->organization)
            ->permissionOverrides()
            ->attach($documents[0], ['effect' => 'allow']);

        $custom = Role::query()->create([
            'organization_id' => $this->organization->getKey(),
            'slug' => 'site-lead',
            'name' => 'Site lead',
            'is_system' => false,
        ]);
        $custom->permissions()->sync($this->permissionIds(['properties.view', 'tasks.view_own']));

        $maintenance = $this->roleSlugs(RoleRegistry::MAINTENANCE);
        $operations = $this->roleSlugs(RoleRegistry::OPERATIONS_MANAGER);

        $access = $this->app->make(AccessControl::class);
        $access->flushOrganization($this->organization);
        $access->flushMemo();
        $this->assertTrue($access->allows($this->rita, 'properties.view', $this->organization));

        $this->artisan('permissions:sync')->assertSuccessful();
        $access->flushMemo();

        // The role is back to its three.
        $this->assertSame(self::CLEANER_PERMISSIONS, $this->roleSlugs(RoleRegistry::CLEANER));

        foreach (self::DROPPED as $permission) {
            $this->assertFalse($access->allows($this->rita, $permission, $this->organization), "A cleaner still has {$permission}.");
        }

        // The hand-given grant stays: that was a person's choice for one member.
        $this->assertTrue($access->allows($this->joao, 'documents.view', $this->organization));
        $this->assertFalse($access->allows($this->joao, 'properties.view', $this->organization));
        $this->assertSame('allow', $this->membershipOf($this->joao, $this->organization)->permissionOverrides()->sole()->pivot->effect);

        // Other roles, and the account's own role, are untouched.
        $this->assertSame($maintenance, $this->roleSlugs(RoleRegistry::MAINTENANCE));
        $this->assertSame($operations, $this->roleSlugs(RoleRegistry::OPERATIONS_MANAGER));
        $this->assertContains('properties.view', $this->roleSlugs(RoleRegistry::MAINTENANCE));
        $this->assertSame(['properties.view', 'tasks.view_own'], $custom->permissions()->pluck('name')->sort()->values()->all());

        // And the API agrees at once.
        $this->actingAsUser($this->rita, $this->organization)->getJson('/api/v1/properties')->assertForbidden();
        $this->actingAsUser($this->rita, $this->organization)->getJson('/api/v1/tasks')->assertOk();
    }

    // ------------------------------------------------------------------

    private function helper(Property $property, User $user): void
    {
        PropertyHelper::query()->create([
            'property_id' => $property->getKey(),
            'role' => PropertyHelper::ROLE_CLEANER,
            'user_id' => $user->getKey(),
            'is_primary' => true,
            'position' => 0,
        ]);
    }

    private function systemRole(string $slug): Role
    {
        return Role::query()->withoutGlobalScopes()->whereNull('organization_id')->where('slug', $slug)->firstOrFail();
    }

    /** @return list<string> */
    private function roleSlugs(string $slug): array
    {
        return $this->systemRole($slug)->permissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function permissionIds(array $slugs): array
    {
        return Permission::query()->whereIn('name', $slugs)->pluck('id')->all();
    }

    /**
     * Every key in a payload, except the counts that share a money word:
     * a checklist's `total` is how many items it has.
     *
     * @return list<string>
     */
    private function keysIn(mixed $value, ?string $parent = null): array
    {
        if (! is_array($value)) {
            return [];
        }

        $keys = [];

        foreach ($value as $key => $child) {
            if (is_string($key) && ! ($parent === 'checklist' && $key === 'total')) {
                $keys[] = $key;
            }

            array_push($keys, ...$this->keysIn($child, is_string($key) ? $key : $parent));
        }

        return array_values(array_unique($keys));
    }
}
