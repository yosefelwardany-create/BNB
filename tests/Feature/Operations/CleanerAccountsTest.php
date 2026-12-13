<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Operations\Models\CleanerProfile;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\OrganizationProvisioner;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Models\Invitation;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as Mail;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * A host's cleaner accounts: added by invitation link or with a password set
 * there and then, their details, and switching them off and on.
 *
 * Only ever the cleaner role. Every name, address and number is invented.
 */
class CleanerAccountsTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $host;

    private Property $azul;

    private Property $verde;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC'));
        Mail::fake();
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->host = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->azul = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Azul']);
        $this->verde = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Verde']);
    }

    public function test_a_host_invites_a_cleaner_and_gets_the_link_once(): void
    {
        $response = $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Rita',
                'last_name' => 'Moss',
                'email' => 'Rita.Moss@example.test',
                'phone' => '+351 900 000 001',
                'notes' => 'Prefers mornings.',
                'pay_rate' => ['amount' => '18.50', 'currency' => 'EUR', 'unit' => 'per_turnover'],
                'properties' => [['property_id' => $this->azul->getKey(), 'rank' => 'primary']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'invited')
            ->assertJsonPath('data.email', 'rita.moss@example.test')
            ->assertJsonPath('data.pay_rate.amount', 1850)
            ->assertJsonPath('data.pay_rate.currency', 'EUR')
            ->assertJsonPath('data.pay_rate.unit', 'per_turnover')
            ->assertJsonPath('data.properties.0.name', 'Casa Azul')
            ->assertJsonPath('data.properties.0.rank', 'primary')
            ->assertJsonPath('meta.accept_url', fn (string $url): bool => str_contains($url, '/invitations/'));

        $invitation = Invitation::query()->where('email', 'rita.moss@example.test')->firstOrFail();
        $this->assertSame([RoleRegistry::CLEANER], $invitation->roles->pluck('slug')->all());

        // Listed as waiting to join, and the link is not shown again.
        $list = $this->getJson('/api/v1/operations/cleaners')->assertOk();
        $this->assertSame(['invited'], array_column($list->json('data'), 'status'));
        $this->assertStringNotContainsString('invitations/', (string) json_encode($list->json()));

        $this->assertSame($response->json('data.id'), $invitation->getKey());
    }

    public function test_an_invited_cleaner_takes_up_their_properties_when_they_join(): void
    {
        $url = $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Rita',
                'email' => 'rita@example.test',
                'phone' => '+351 900 000 002',
                'properties' => [
                    ['property_id' => $this->azul->getKey(), 'rank' => 'primary'],
                    ['property_id' => $this->verde->getKey(), 'rank' => 'backup'],
                ],
            ])
            ->assertCreated()
            ->json('meta.accept_url');

        $token = basename((string) $url);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/invitations/accept', [
            'token' => $token,
            'first_name' => 'Rita',
            'last_name' => 'Moss',
            'password' => 'a-long-secret-123',
            'password_confirmation' => 'a-long-secret-123',
        ])->assertOk();

        $rita = User::query()->where('email', 'rita@example.test')->firstOrFail();
        $this->actingForOrganization($this->organization);

        $this->assertSame('+351 900 000 002', CleanerProfile::query()->where('user_id', $rita->getKey())->value('phone'));
        $this->assertTrue(PropertyHelper::query()->where('property_id', $this->azul->getKey())->where('user_id', $rita->getKey())->value('is_primary'));
        $this->assertFalse(PropertyHelper::query()->where('property_id', $this->verde->getKey())->where('user_id', $rita->getKey())->value('is_primary'));

        $row = collect($this->actingAsUser($this->host, $this->organization)->getJson('/api/v1/operations/cleaners')->json('data'))->firstWhere('id', $rita->getKey());
        $this->assertSame('active', $row['status']);
        $this->assertSame(['Casa Azul', 'Casa Verde'], array_column($row['properties'], 'name'));
    }

    public function test_a_host_can_set_a_password_now_and_it_is_never_echoed_or_logged(): void
    {
        $response = $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Joao',
                'last_name' => 'Pires',
                'email' => 'joao@example.test',
                'access' => 'password',
                'password' => 'clean-and-shiny-42',
                'properties' => [['property_id' => $this->azul->getKey(), 'rank' => 'backup']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('meta.accept_url', null);

        $this->assertStringNotContainsString('clean-and-shiny-42', $response->getContent());

        $joao = User::query()->where('email', 'joao@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('clean-and-shiny-42', $joao->password));

        $membership = $this->membershipOf($joao, $this->organization);
        $this->assertSame(MembershipStatus::Active, $membership->status);
        $this->assertSame([RoleRegistry::CLEANER], $membership->roles->pluck('slug')->all());
        $this->assertSame('staff', $membership->default_portal);

        // Audited as who set it, never what it is.
        $audit = AuditLog::query()->where('action', 'cleaner.password_set')->firstOrFail();
        $this->assertStringContainsString('Password set by Nora Vale', (string) $audit->description);
        $this->assertStringNotContainsString('clean-and-shiny-42', (string) json_encode(AuditLog::query()->get()->toArray()));

        // They can sign in at once.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => 'joao@example.test', 'password' => 'clean-and-shiny-42'])->assertOk();
    }

    public function test_a_password_is_never_set_on_an_existing_login(): void
    {
        $other = $this->createOrganization();
        $this->createUser($other, [RoleRegistry::CLEANER], ['email' => 'shared@example.test']);
        $this->actingForOrganization($this->organization);

        $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Shared',
                'email' => 'shared@example.test',
                'access' => 'password',
                'password' => 'takeover-attempt-1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertFalse(Hash::check('takeover-attempt-1', User::query()->where('email', 'shared@example.test')->value('password')));
    }

    public function test_only_the_cleaner_role_can_be_created_here(): void
    {
        $this->actingAsUser($this->host, $this->organization);

        foreach ([
            ['role' => RoleRegistry::ORGANIZATION_ADMIN],
            ['role' => RoleRegistry::PROPERTY_MANAGER],
            ['role_ids' => ['01jexample0000000000000000']],
            ['allow' => ['financials.view']],
        ] as $extra) {
            $this->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Eve',
                'email' => 'eve-'.count($extra).'-'.array_key_first($extra).'@example.test',
                'access' => 'password',
                'password' => 'not-a-cleaner-123',
                ...$extra,
            ])->assertUnprocessable();
        }

        $this->assertSame(0, User::query()->where('email', 'like', 'eve-%')->count());
        $this->assertSame(0, Invitation::query()->where('email', 'like', 'eve-%')->count());
    }

    public function test_the_fields_are_validated(): void
    {
        $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'email' => 'not-an-email',
                'access' => 'password',
                'password' => 'short',
                'pay_rate' => ['amount' => 'lots', 'currency' => 'XXX', 'unit' => 'per_week'],
                'properties' => [['property_id' => 'nope', 'rank' => 'captain']],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'first_name', 'email', 'password',
                'pay_rate.amount', 'pay_rate.currency', 'pay_rate.unit',
                'properties.0.rank',
            ]);

        // A property from another account is not one this host can give.
        $elsewhere = $this->propertyIn($this->createOrganization(), 'UTC');
        $this->actingForOrganization($this->organization);

        $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', [
                'first_name' => 'Rita',
                'email' => 'rita@example.test',
                'properties' => [['property_id' => $elsewhere->getKey(), 'rank' => 'primary']],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('properties');
    }

    public function test_somebody_who_cannot_invite_cannot_add_a_cleaner(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($agent, $this->organization)
            ->postJson('/api/v1/operations/cleaners', ['first_name' => 'Rita', 'email' => 'rita@example.test'])
            ->assertForbidden();

        $this->getJson('/api/v1/operations/cleaners')->assertForbidden();
    }

    public function test_a_host_edits_a_cleaners_details_but_not_their_sign_in(): void
    {
        $rita = $this->cleaner('Rita', 'Moss');

        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/operations/cleaners/{$rita->getKey()}", [
                'first_name' => 'Rita',
                'last_name' => 'Moss-Silva',
                'phone' => '+351 900 000 003',
                'notes' => 'Has a key to the bin store.',
                'pay_rate' => ['amount' => '12', 'currency' => 'EUR', 'unit' => 'per_hour'],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Rita Moss-Silva')
            ->assertJsonPath('data.phone', '+351 900 000 003')
            ->assertJsonPath('data.pay_rate.amount', 1200)
            ->assertJsonPath('data.pay_rate.unit', 'per_hour');

        $this->patchJson("/api/v1/operations/cleaners/{$rita->getKey()}", ['email' => 'mine@example.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->patchJson("/api/v1/operations/cleaners/{$rita->getKey()}", ['pay_rate' => null])
            ->assertOk()
            ->assertJsonPath('data.pay_rate', null);

        // Somebody who is not a cleaner cannot be edited through this door.
        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/operations/cleaners/{$manager->getKey()}", ['first_name' => 'Hacked'])
            ->assertNotFound();
        $this->assertNotSame('Hacked', $manager->fresh()->first_name);
    }

    public function test_a_login_shared_with_another_account_keeps_its_own_name(): void
    {
        $rita = $this->cleaner('Rita', 'Moss');
        $this->app->make(OrganizationProvisioner::class)
            ->attachUser($this->createOrganization(), $rita, [RoleRegistry::CLEANER]);
        $this->actingForOrganization($this->organization);

        $this->actingAsUser($this->host, $this->organization)
            ->patchJson("/api/v1/operations/cleaners/{$rita->getKey()}", ['last_name' => 'Other'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('first_name');

        $this->assertSame('Moss', $rita->fresh()->last_name);
    }

    public function test_switching_a_cleaner_off_and_on(): void
    {
        $rita = $this->cleaner('Rita', 'Moss');

        $this->actingAsUser($this->host, $this->organization)
            ->postJson("/api/v1/operations/cleaners/{$rita->getKey()}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.status', 'deactivated');

        $this->assertSame(MembershipStatus::Suspended, $this->membershipOf($rita, $this->organization)->status);

        // They cannot sign in any more, and an open session stops working.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $rita->email, 'password' => 'password-for-tests-1234'])->assertUnprocessable();
        $this->app->make(AccessControl::class)->flushMemo();
        $this->actingAsUser($rita, $this->organization)->getJson('/api/v1/operations/turnovers')->assertForbidden();

        // Listed as switched off, and offered to nobody.
        $this->actingAsUser($this->host, $this->organization);
        $this->assertSame('deactivated', collect($this->getJson('/api/v1/operations/cleaners')->json('data'))->firstWhere('id', $rita->getKey())['status']);
        $this->assertSame([], $this->getJson('/api/v1/operations/cleaners/options')->json('data'));

        $this->postJson("/api/v1/operations/cleaners/{$rita->getKey()}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertSame([$rita->getKey()], array_column($this->getJson('/api/v1/operations/cleaners/options')->json('data'), 'id'));
    }

    public function test_an_invitation_can_be_renewed_and_withdrawn(): void
    {
        $first = $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners', ['first_name' => 'Rita', 'email' => 'rita@example.test', 'phone' => '+351 900 000 004'])
            ->assertCreated();

        $renewed = $this->postJson("/api/v1/operations/cleaners/{$first->json('data.id')}/invitation")
            ->assertOk()
            ->assertJsonPath('data.status', 'invited')
            ->assertJsonPath('data.phone', '+351 900 000 004');

        $this->assertNotSame($first->json('meta.accept_url'), $renewed->json('meta.accept_url'));
        $this->assertSame(1, Invitation::query()->pending()->where('email', 'rita@example.test')->count());

        $this->deleteJson("/api/v1/operations/cleaners/{$renewed->json('data.id')}/invitation")->assertOk();

        $this->assertSame([], $this->getJson('/api/v1/operations/cleaners')->json('data'));
        $this->assertSame(0, CleanerProfile::query()->count());
    }

    public function test_the_list_counts_each_cleaners_upcoming_turnovers(): void
    {
        $rita = $this->cleaner('Rita', 'Moss');
        $this->azulHelper($rita, true);

        $soon = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));
        $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 5), $this->localDate($this->azul, 7)));
        $this->assertSame($rita->getKey(), $soon->assigned_to_id);

        $row = collect($this->actingAsUser($this->host, $this->organization)->getJson('/api/v1/operations/cleaners')->json('data'))
            ->firstWhere('id', $rita->getKey());

        $this->assertSame(2, $row['upcoming_turnovers']);
        $this->assertSame([['id' => $this->azul->getKey(), 'name' => 'Casa Azul', 'rank' => 'primary']], $row['properties']);
    }

    // ------------------------------------------------------------------

    private function cleaner(string $first, string $last): User
    {
        return $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => $first, 'last_name' => $last]);
    }

    private function azulHelper(User $user, bool $primary, int $position = 0): void
    {
        PropertyHelper::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->azul->getKey(),
            'role' => PropertyHelper::ROLE_CLEANER,
            'user_id' => $user->getKey(),
            'is_primary' => $primary,
            'position' => $position,
        ]);
    }

    private function membership(User $user): Membership
    {
        return $this->membershipOf($user, $this->organization);
    }
}
