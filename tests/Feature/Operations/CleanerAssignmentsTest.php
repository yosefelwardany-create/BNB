<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyHelper;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * Who cleans where, and which cleaner each turnover goes to.
 *
 * The rule is one rule: the property's primary cleaner if they can take
 * work, else the first backup who can, else nobody (Unassigned). Nothing
 * ever takes a turnover from somebody who already has it, except their being
 * switched off. Every name and number is invented.
 */
class CleanerAssignmentsTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $host;

    private User $rita;

    private User $joao;

    private User $ana;

    private Property $azul;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC'));
        Http::fake();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR']);
        $this->host = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER], ['first_name' => 'Nora', 'last_name' => 'Vale']);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->joao = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Joao', 'last_name' => 'Pires']);
        $this->ana = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Ana', 'last_name' => 'Brito']);
        $this->azul = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Azul']);
    }

    public function test_the_options_list_puts_the_primary_first_then_the_backups_then_everyone_else(): void
    {
        $zed = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Zed', 'last_name' => 'Quill']);
        $gone = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Gone', 'last_name' => 'Away']);
        $this->membershipOf($gone, $this->organization)->forceFill(['status' => 'suspended'])->save();
        // Not a cleaner: never in the list.
        $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER], ['first_name' => 'Aaron', 'last_name' => 'Boss']);

        $this->helper($this->azul, $zed, primary: false, position: 2);
        $this->helper($this->azul, $this->joao, primary: true, position: 0);
        $this->helper($this->azul, $this->ana, primary: false, position: 1);
        // A number in somebody's phone: kept, but no login to list.
        PropertyHelper::query()->create(['property_id' => $this->azul->getKey(), 'role' => 'cleaner', 'name' => 'Night cover', 'phone' => '+351 900 000 009', 'position' => 3]);

        $options = $this->actingAsUser($this->host, $this->organization)
            ->getJson('/api/v1/operations/cleaners/options?property_id='.$this->azul->getKey())
            ->assertOk()
            ->json('data');

        $this->assertSame(['Joao Pires', 'Ana Brito', 'Zed Quill', 'Rita Moss'], array_column($options, 'name'));
        $this->assertSame(['primary', 'backup', 'backup', null], array_column($options, 'rank'));
        $this->assertSame(['id' => $this->joao->getKey(), 'name' => 'Joao Pires', 'initials' => 'JP', 'rank' => 'primary', 'active' => true], $options[0]);

        // Without a property: every active cleaner by name, no ranks.
        $all = $this->getJson('/api/v1/operations/cleaners/options')->assertOk()->json('data');
        $this->assertSame(['Ana Brito', 'Joao Pires', 'Rita Moss', 'Zed Quill'], array_column($all, 'name'));
        $this->assertSame([null, null, null, null], array_column($all, 'rank'));

        // Gated like the rest of the cleaner screens.
        $this->actingAsUser($this->rita, $this->organization)->getJson('/api/v1/operations/cleaners/options')->assertForbidden();
    }

    public function test_a_host_replaces_a_propertys_cleaners_and_access_notes(): void
    {
        $this->helper($this->azul, $this->rita, primary: true);
        PropertyHelper::query()->create(['property_id' => $this->azul->getKey(), 'role' => 'cleaner', 'name' => 'Night cover', 'phone' => '+351 900 000 009', 'is_primary' => false, 'position' => 1]);

        $row = $this->actingAsUser($this->host, $this->organization)
            ->putJson("/api/v1/operations/cleaners/assignments/{$this->azul->getKey()}", [
                'primary_id' => $this->joao->getKey(),
                'backup_ids' => [$this->ana->getKey(), $this->rita->getKey()],
                'cleaner_access_notes' => 'Lockbox by the blue door, code from the portal. Van parks in bay 4.',
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame($this->joao->getKey(), $row['primary']['id']);
        $this->assertSame([$this->ana->getKey(), $this->rita->getKey()], array_column($row['backups'], 'id'));
        $this->assertSame('Lockbox by the blue door, code from the portal. Van parks in bay 4.', $row['cleaner_access_notes']);
        $this->assertSame(['Night cover'], array_column($row['contacts'], 'name'));
        $this->assertSame('Lockbox by the blue door, code from the portal. Van parks in bay 4.', $this->azul->fresh()->cleaner_access_notes);

        // Replacing again drops whoever is not named, keeps the phone contact.
        $this->putJson("/api/v1/operations/cleaners/assignments/{$this->azul->getKey()}", ['primary_id' => $this->rita->getKey(), 'backup_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.primary.id', $this->rita->getKey())
            ->assertJsonPath('data.backups', []);

        $this->assertSame(2, PropertyHelper::query()->where('property_id', $this->azul->getKey())->count());
        $this->assertSame(1, PropertyHelper::query()->where('property_id', $this->azul->getKey())->where('is_primary', true)->count());

        // The panel lists every property with its cleaners.
        $this->getJson('/api/v1/operations/cleaners/assignments')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Casa Azul')
            ->assertJsonPath('data.0.primary.name', 'Rita Moss');

        // Only people on the team can be named.
        $stranger = $this->createUser($this->createOrganization(), [RoleRegistry::CLEANER]);
        $this->actingForOrganization($this->organization);
        $this->putJson("/api/v1/operations/cleaners/assignments/{$this->azul->getKey()}", ['primary_id' => $stranger->getKey()])
            ->assertUnprocessable();

        // A cleaner cannot change who cleans where.
        $this->actingAsUser($this->rita, $this->organization)
            ->putJson("/api/v1/operations/cleaners/assignments/{$this->azul->getKey()}", ['primary_id' => $this->rita->getKey()])
            ->assertForbidden();
    }

    public function test_a_limited_host_sees_and_changes_only_their_properties(): void
    {
        $verde = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Verde']);
        $limited = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $this->membershipOf($limited, $this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->sync([$verde->getKey()]);

        $this->actingAsUser($limited, $this->organization)
            ->getJson('/api/v1/operations/cleaners/assignments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Casa Verde');

        $this->putJson("/api/v1/operations/cleaners/assignments/{$this->azul->getKey()}", ['primary_id' => $this->rita->getKey()])
            ->assertNotFound();

        $this->getJson('/api/v1/operations/cleaners/options?property_id='.$this->azul->getKey())->assertNotFound();
    }

    public function test_a_new_turnover_goes_to_the_primary_cleaner(): void
    {
        $this->helper($this->azul, $this->joao, primary: false, position: 1);
        $this->helper($this->azul, $this->rita, primary: true, position: 0);

        $task = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));

        $this->assertSame($this->rita->getKey(), $task->assigned_to_id);
        $this->assertSame(TaskStatus::Assigned, $task->status);
        $this->assertSame(TurnoverState::Scheduled, $task->turnoverState());
    }

    public function test_it_falls_back_to_the_first_active_backup_then_to_nobody(): void
    {
        $this->helper($this->azul, $this->rita, primary: true, position: 0);
        $this->helper($this->azul, $this->joao, primary: false, position: 1);
        $this->helper($this->azul, $this->ana, primary: false, position: 2);

        $this->membershipOf($this->rita, $this->organization)->forceFill(['status' => 'suspended'])->save();

        $task = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));
        $this->assertSame($this->joao->getKey(), $task->assigned_to_id);

        $this->membershipOf($this->joao, $this->organization)->forceFill(['status' => 'suspended'])->save();
        $this->membershipOf($this->ana, $this->organization)->forceFill(['status' => 'suspended'])->save();

        $nobody = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 5), $this->localDate($this->azul, 7)));
        $this->assertNull($nobody->assigned_to_id);
        $this->assertSame(TurnoverState::Unassigned, $nobody->turnoverState());
    }

    public function test_a_contact_without_a_login_is_never_given_work(): void
    {
        PropertyHelper::query()->create(['property_id' => $this->azul->getKey(), 'role' => 'cleaner', 'name' => 'Night cover', 'phone' => '+351 900 000 009', 'is_primary' => true, 'position' => 0]);
        $this->helper($this->azul, $this->ana, primary: false, position: 1);

        $task = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));

        $this->assertSame($this->ana->getKey(), $task->assigned_to_id);
    }

    public function test_rerunning_the_scheduler_reassigns_nothing(): void
    {
        $this->helper($this->azul, $this->rita, primary: true);
        $reservation = $this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3));
        $task = $this->turnoverFor($reservation);

        // The host moves it by hand; then the primary changes.
        $this->app->make(TaskService::class)->assign($task, $this->joao->getKey());
        PropertyHelper::query()->where('user_id', $this->rita->getKey())->update(['user_id' => $this->ana->getKey()]);

        $this->turnoverFor($reservation);
        $this->artisan('operations:generate-turnover-tasks')->assertSuccessful();
        $this->artisan('operations:assign-unassigned-turnovers')->assertSuccessful();

        $this->assertSame($this->joao->getKey(), $task->fresh()->assigned_to_id);
    }

    public function test_the_command_assigns_only_open_unassigned_upcoming_turnovers_and_is_idempotent(): void
    {
        // Created before anybody was set up for the property: unassigned.
        $upcoming = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));
        $taken = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 4), $this->localDate($this->azul, 6)));
        $started = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 7), $this->localDate($this->azul, 9)));
        // Its window opened days ago, but the next guest is still to come:
        // still work to do, so it counts as upcoming.
        $outstanding = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, -6), $this->localDate($this->azul, -3)));
        // Long gone: its deadline passed with nobody arriving after it.
        $rosa = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Rosa']);
        $past = $this->turnoverFor($this->stay($rosa, $this->localDate($rosa, -6), $this->localDate($rosa, -3)));
        $this->helper($rosa, $this->rita, primary: true);
        $this->assertNull($upcoming->assigned_to_id);
        $this->assertTrue($past->due_at->isPast());

        $this->app->make(TaskService::class)->assign($taken, $this->joao->getKey());
        $started->forceFill(['status' => TaskStatus::InProgress, 'started_at' => now()])->save();

        $this->helper($this->azul, $this->rita, primary: true);

        $this->assertSame(0, Artisan::call('operations:assign-unassigned-turnovers'));
        $this->assertStringContainsString('2 assigned', Artisan::output());

        $this->assertSame($this->rita->getKey(), $upcoming->fresh()->assigned_to_id);
        $this->assertSame($this->rita->getKey(), $outstanding->fresh()->assigned_to_id);
        $this->assertSame($this->joao->getKey(), $taken->fresh()->assigned_to_id);
        $this->assertNull($started->fresh()->assigned_to_id);
        $this->assertNull($past->fresh()->assigned_to_id);

        $notified = Notification::query()->where('type', 'task.assigned')->where('user_id', $this->rita->getKey())->count();

        $this->assertSame(0, Artisan::call('operations:assign-unassigned-turnovers'));
        $this->assertStringContainsString('0 assigned', Artisan::output());

        $this->assertSame($notified, Notification::query()->where('type', 'task.assigned')->where('user_id', $this->rita->getKey())->count());
    }

    public function test_the_host_button_assigns_unassigned_turnovers_and_says_how_many(): void
    {
        $verde = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Verde']);
        $one = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));
        $two = $this->turnoverFor($this->stay($verde, $this->localDate($verde, 1), $this->localDate($verde, 3)));
        $this->helper($this->azul, $this->rita, primary: true);

        $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/cleaners/assign-unassigned')
            ->assertOk()
            ->assertJsonPath('data.assigned', 1)
            ->assertJsonPath('data.unassigned', 1);

        $this->assertSame($this->rita->getKey(), $one->fresh()->assigned_to_id);
        $this->assertNull($two->fresh()->assigned_to_id);

        $this->postJson('/api/v1/operations/cleaners/assign-unassigned')
            ->assertOk()
            ->assertJsonPath('data.assigned', 0);

        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/operations/cleaners/assign-unassigned')
            ->assertForbidden();
    }

    public function test_a_cleaner_is_told_when_a_turnover_becomes_theirs_and_when_it_moves(): void
    {
        $this->helper($this->azul, $this->rita, primary: true);
        $task = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));

        // Auto-assigned at creation.
        $told = Notification::query()->where('type', 'task.assigned')->where('user_id', $this->rita->getKey())->sole();
        $this->assertSame('/turnovers?task='.$task->getKey(), $told->url);
        $this->assertStringContainsString('Casa Azul', $told->title);

        // By hand, through the existing assign endpoint a 1-click reassign uses.
        $this->actingAsUser($this->host, $this->organization)
            ->postJson("/api/v1/tasks/{$task->getKey()}/assign", ['assigned_to_id' => $this->joao->getKey()])
            ->assertOk();

        $toJoao = Notification::query()->where('type', 'task.assigned')->where('user_id', $this->joao->getKey())->sole();
        $this->assertSame('/turnovers?task='.$task->getKey(), $toJoao->url);

        $moved = Notification::query()->where('type', 'task.unassigned')->where('user_id', $this->rita->getKey())->sole();
        $this->assertStringContainsString('Turnover moved', $moved->title);

        // Nothing a cleaner reads names the guest or a price.
        foreach (Notification::query()->whereIn('user_id', [$this->rita->getKey(), $this->joao->getKey()])->get() as $notification) {
            $text = $notification->title.' '.$notification->body;
            $this->assertStringNotContainsString('Sam', $text);
            $this->assertStringNotContainsString('Rivers', $text);
            $this->assertStringNotContainsString('EUR', $text);
            $this->assertStringNotContainsString($task->reservation->confirmation_code, $text);
        }

        // The person assigning is never told about their own action.
        $this->postJson("/api/v1/tasks/{$task->getKey()}/assign", ['assigned_to_id' => $this->host->getKey()])->assertOk();
        $this->assertSame(0, Notification::query()->where('user_id', $this->host->getKey())->where('type', 'task.assigned')->count());

        // Taking everybody off puts it back to Unassigned.
        $this->postJson("/api/v1/tasks/{$task->getKey()}/assign", ['assigned_to_id' => null])->assertOk();
        $this->assertSame(TurnoverState::Unassigned, $task->fresh()->turnoverState());
    }

    public function test_switching_a_cleaner_off_hands_their_upcoming_turnovers_to_the_next_backup(): void
    {
        $verde = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Casa Verde']);
        $this->helper($this->azul, $this->rita, primary: true, position: 0);
        $this->helper($this->azul, $this->joao, primary: false, position: 1);
        $this->helper($verde, $this->rita, primary: true, position: 0);

        $azulClean = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));
        $verdeClean = $this->turnoverFor($this->stay($verde, $this->localDate($verde, 1), $this->localDate($verde, 3)));
        $underway = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, -2), $this->localDate($this->azul, 0)));
        $underway->forceFill(['status' => TaskStatus::InProgress, 'started_at' => now()])->save();
        $this->assertSame($this->rita->getKey(), $azulClean->assigned_to_id);

        // Operations managers hand out work but do not switch logins off.
        $this->actingAsUser($this->host, $this->organization)
            ->postJson("/api/v1/operations/cleaners/{$this->rita->getKey()}/deactivate")
            ->assertForbidden();

        $admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN], ['first_name' => 'Ines', 'last_name' => 'Lago']);

        $this->actingAsUser($admin, $this->organization)
            ->postJson("/api/v1/operations/cleaners/{$this->rita->getKey()}/deactivate")
            ->assertOk()
            ->assertJsonPath('meta.moved', 1)
            ->assertJsonPath('meta.unassigned', 1);

        $this->assertSame($this->joao->getKey(), $azulClean->fresh()->assigned_to_id);
        $this->assertNull($verdeClean->fresh()->assigned_to_id);
        $this->assertSame(TurnoverState::Unassigned, $verdeClean->fresh()->turnoverState());
        // Work already under way is left with whoever is doing it.
        $this->assertSame($this->rita->getKey(), $underway->fresh()->assigned_to_id);

        // The people who assign work are told (the admin acted, so only the
        // operations manager hears); the switched-off cleaner is not.
        $this->assertSame(1, Notification::query()->where('type', 'task.cleaner_handover')->where('user_id', $this->host->getKey())->count());
        $this->assertSame(0, Notification::query()->where('type', 'task.unassigned')->where('user_id', $this->rita->getKey())->count());

        // And no new turnover goes to them.
        $next = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 10), $this->localDate($this->azul, 12)));
        $this->assertSame($this->joao->getKey(), $next->assigned_to_id);
    }

    public function test_switching_off_from_the_team_screen_hands_work_on_too(): void
    {
        $this->helper($this->azul, $this->rita, primary: true, position: 0);
        $this->helper($this->azul, $this->joao, primary: false, position: 1);
        $task = $this->turnoverFor($this->stay($this->azul, $this->localDate($this->azul, 1), $this->localDate($this->azul, 3)));

        $admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $this->membershipOf($this->rita, $this->organization);

        $this->actingAsUser($admin, $this->organization)
            ->postJson("/api/v1/team/{$membership->getKey()}/deactivate")
            ->assertOk();

        $this->assertSame($this->joao->getKey(), $task->fresh()->assigned_to_id);
    }

    // ------------------------------------------------------------------

    private function helper(Property $property, User $user, bool $primary, int $position = 0): void
    {
        PropertyHelper::query()->create([
            'property_id' => $property->getKey(),
            'role' => PropertyHelper::ROLE_CLEANER,
            'user_id' => $user->getKey(),
            'is_primary' => $primary,
            'position' => $position,
        ]);
    }
}
