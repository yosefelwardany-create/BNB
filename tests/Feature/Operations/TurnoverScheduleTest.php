<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskComment;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Support\TurnoverStateFilter;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\Concerns\BuildsTurnovers;
use Tests\TestCase;

/**
 * The host's turnover schedule: every clean tied to a departure (and every
 * re-clean) in a date range, with the next arrival, the window between them,
 * who is on it, where it stands and how far the checklist has got.
 *
 * Invented places and people throughout.
 */
class TurnoverScheduleTest extends TestCase
{
    use BuildsTurnovers;
    use RefreshDatabase;

    private Organization $organization;

    private User $manager;

    private User $rita;

    private User $omar;

    private TaskService $tasks;

    protected function setUp(): void
    {
        parent::setUp();

        // Saturday 12 December 2026, noon in Lisbon.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC'));

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'Europe/Lisbon']);
        $this->manager = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $this->rita = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Rita', 'last_name' => 'Moss']);
        $this->omar = $this->createUser($this->organization, [RoleRegistry::CLEANER], ['first_name' => 'Omar', 'last_name' => 'Haddad']);
        $this->tasks = $this->app->make(TaskService::class);
    }

    public function test_a_turnover_carries_its_times_flags_cleaner_state_and_progress(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);

        // Leaves at 13:00 (a late checkout); the next guest comes at 14:00 the
        // same day (an early check-in): one hour to turn it.
        $leaving = $this->stay($property, '2026-12-09', '2026-12-14', ['check_out_time' => '13:00']);
        $arriving = $this->stay($property, '2026-12-14', '2026-12-18', ['check_in_time' => '14:00']);
        $task = $this->turnoverFor($leaving);
        $this->tasks->assign($task, $this->rita->getKey());
        $this->tasks->attachChecklistItems($task, [['label' => 'Strip the beds', 'section' => 'Bedroom'], ['label' => 'Wipe the hob', 'section' => 'Kitchen']]);
        $task->checklistItems()->first()->forceFill(['status' => 'passed'])->save();
        $this->photoOn($task);

        $row = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-14&to=2026-12-14')
            ->assertOk()
            ->json('data.0');

        $this->assertSame($task->getKey(), $row['id']);
        $this->assertSame('2026-12-14', $row['day']);
        $this->assertSame('Europe/Lisbon', $row['timezone']);
        $this->assertSame('Alfama Loft', $row['property']['name']);
        $this->assertSame('Europe/Lisbon', $row['property']['timezone']);
        $this->assertArrayHasKey('photo_url', $row['property']);

        $this->assertSame($property->localDateTime('2026-12-14', '13:00')->toIso8601String(), $row['checkout']['at']);
        $this->assertTrue($row['checkout']['late']);
        $this->assertSame($arriving->getKey(), $row['next_check_in']['reservation_id']);
        $this->assertSame($property->localDateTime('2026-12-14', '14:00')->toIso8601String(), $row['next_check_in']['at']);
        $this->assertTrue($row['next_check_in']['early']);
        $this->assertSame(60, $row['window_minutes']);
        $this->assertTrue($row['same_day']);
        $this->assertTrue($row['tight']);

        $this->assertSame(['id' => $this->rita->getKey(), 'name' => 'Rita Moss', 'initials' => 'RM'], $row['assignee']);
        $this->assertSame('scheduled', $row['state']);
        $this->assertSame('Scheduled', $row['state_label']);
        $this->assertSame('sky', $row['state_colour']);
        $this->assertSame(['done' => 1, 'total' => 2], $row['checklist']);
        $this->assertSame(1, $row['media_count']);
        $this->assertNull($row['issue_summary']);
        $this->assertNull($row['reclean']);
        $this->assertFalse($row['is_reclean']);
        $this->assertSame(120, $row['timer']['estimated_minutes']);
        $this->assertNull($row['timer']['started_at']);
    }

    public function test_an_ordinary_turnover_is_neither_same_day_nor_tight(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $this->turnoverFor($this->stay($property, '2026-12-09', '2026-12-14'));
        $this->stay($property, '2026-12-16', '2026-12-18');

        $row = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-14&to=2026-12-14')
            ->assertOk()
            ->json('data.0');

        $this->assertFalse($row['same_day']);
        $this->assertFalse($row['tight']);
        $this->assertFalse($row['checkout']['late']);
        $this->assertFalse($row['next_check_in']['early']);
        $this->assertSame('unassigned', $row['state']);
        $this->assertSame(240, $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-14&to=2026-12-14')->json('meta.tight_minutes'));
    }

    public function test_the_range_is_each_propertys_own_calendar_day(): void
    {
        $lisbon = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $auckland = $this->propertyIn($this->organization, 'Pacific/Auckland', ['name' => 'Harbour Studio']);

        $inside = $this->turnoverFor($this->stay($lisbon, '2026-12-10', '2026-12-15'));
        $alsoInside = $this->turnoverFor($this->stay($auckland, '2026-12-10', '2026-12-15'));
        $this->turnoverFor($this->stay($lisbon, '2026-12-10', '2026-12-16'));
        $this->turnoverFor($this->stay($auckland, '2026-12-10', '2026-12-14'));

        $response = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-15&to=2026-12-15')
            ->assertOk();

        $this->assertEqualsCanonicalizing([$inside->getKey(), $alsoInside->getKey()], collect($response->json('data'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing(['Europe/Lisbon', 'Pacific/Auckland'], $response->json('meta.timezones'));
    }

    public function test_without_a_range_it_shows_this_week_and_a_long_range_is_refused(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        // Monday 7 to Sunday 13 December is this week.
        $thisWeek = $this->turnoverFor($this->stay($property, '2026-12-05', '2026-12-08'));
        $this->turnoverFor($this->stay($property, '2026-12-12', '2026-12-15'));

        $response = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule')
            ->assertOk();

        $this->assertSame('2026-12-07', $response->json('meta.from'));
        $this->assertSame('2026-12-13', $response->json('meta.to'));
        $this->assertSame([$thisWeek->getKey()], collect($response->json('data'))->pluck('id')->all());

        $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-01&to=2027-02-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-10&to=2026-12-01')
            ->assertUnprocessable();
    }

    public function test_it_filters_by_property_cleaner_state_and_the_quick_filters(): void
    {
        $alfama = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $baixa = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Baixa Flat']);

        // Alfama: Rita's, with a guest arriving the same day.
        $ritas = $this->turnoverFor($this->stay($alfama, '2026-12-10', '2026-12-14'));
        $this->stay($alfama, '2026-12-14', '2026-12-17');
        $this->tasks->assign($ritas, $this->rita->getKey());

        // Baixa: nobody on it yet.
        $nobodys = $this->turnoverFor($this->stay($baixa, '2026-12-10', '2026-12-14'));

        // Baixa later in the week: Omar's, with an issue flagged.
        $omars = $this->turnoverFor($this->stay($baixa, '2026-12-15', '2026-12-17'));
        $this->tasks->assign($omars, $this->omar->getKey());
        $omars->forceFill(['issue_flagged_at' => now(), 'issue_summary' => 'Broken lamp in the hall'])->save();

        $this->actingAsUser($this->manager, $this->organization);
        $ids = fn (string $query): array => collect($this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-13&to=2026-12-19&'.$query)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$nobodys->getKey(), $omars->getKey()], $ids('property_ids[]='.$baixa->getKey()));
        $this->assertEqualsCanonicalizing([$nobodys->getKey(), $omars->getKey()], $ids('property_ids='.$baixa->getKey()));
        $this->assertSame([$ritas->getKey()], $ids('cleaner_ids[]='.$this->rita->getKey()));
        $this->assertSame([$nobodys->getKey()], $ids('states[]=unassigned'));
        $this->assertEqualsCanonicalizing([$ritas->getKey(), $omars->getKey()], $ids('states[]=scheduled&states[]=issue_flagged'));
        $this->assertSame([$nobodys->getKey()], $ids('only=unassigned'));
        $this->assertSame([$ritas->getKey()], $ids('only=same_day'));
        $this->assertSame([$omars->getKey()], $ids('only=issues'));

        $meta = $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-13&to=2026-12-19&states[]=ready')->assertOk()->json('meta');

        // The chips count what the range holds, whatever state is picked.
        $this->assertSame(3, $meta['counts']['total']);
        $this->assertSame(1, $meta['counts']['states']['unassigned']);
        $this->assertSame(1, $meta['counts']['states']['scheduled']);
        $this->assertSame(1, $meta['counts']['states']['issue_flagged']);
        $this->assertSame(0, $meta['counts']['states']['ready']);
        $this->assertSame(['unassigned' => 1, 'same_day' => 1, 'issues' => 1], $meta['counts']['quick']);

        $this->getJson('/api/v1/operations/turnovers/schedule?states[]=nonsense')->assertUnprocessable();
        $this->getJson('/api/v1/operations/turnovers/schedule?only=everything')->assertUnprocessable();
    }

    public function test_the_state_filter_agrees_with_the_one_place_states_are_decided(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $made = [];

        $variants = [
            ['status' => 'pending'],
            ['status' => 'pending', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'assigned', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'accepted', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'in_progress', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'in_progress', 'assigned_to_id' => $this->rita->getKey(), 'issue_flagged_at' => now()],
            ['status' => 'pending', 'issue_flagged_at' => now()],
            ['status' => 'blocked', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'completed', 'assigned_to_id' => $this->rita->getKey()],
            ['status' => 'completed', 'assigned_to_id' => $this->rita->getKey(), 'issue_flagged_at' => now()],
            ['status' => 'completed', 'assigned_to_id' => $this->rita->getKey(), 'needs_reclean_at' => now()],
            ['status' => 'cancelled'],
            ['status' => 'cancelled', 'needs_reclean_at' => now()],
        ];

        foreach ($variants as $index => $attributes) {
            $task = $this->turnoverFor($this->stay($property, '2026-11-20', CarbonImmutable::parse('2026-12-01')->addDays($index)->toDateString()));
            $task->forceFill($attributes)->save();
            $made[] = $task->fresh();
        }

        foreach (TurnoverState::cases() as $state) {
            $expected = collect($made)->filter(fn (Task $task): bool => TurnoverState::of($task) === $state)->map->getKey()->values()->all();

            $query = Task::query()->whereKey(collect($made)->map->getKey()->all());
            TurnoverStateFilter::apply($query, [$state]);

            $this->assertEqualsCanonicalizing($expected, $query->pluck('id')->all(), sprintf('The %s filter disagrees with TurnoverState::of().', $state->value));
        }
    }

    public function test_a_reclean_is_on_the_schedule_and_the_clean_it_redoes_points_at_it(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $first = $this->turnoverFor($this->stay($property, '2026-12-08', '2026-12-12'));
        $first->forceFill(['status' => TaskStatus::Completed, 'completed_at' => now()->subHour(), 'needs_reclean_at' => now()])->save();

        $again = $this->tasks->create([
            'kind' => TaskKind::Cleaning,
            'title' => 'Re-clean',
            'property_id' => $property->getKey(),
            'reservation_id' => $first->reservation_id,
            'reclean_of_id' => $first->getKey(),
            'scheduled_start' => now(),
            'scheduled_end' => now()->addHour(),
            'assigned_to_id' => $this->rita->getKey(),
        ]);

        $rows = collect($this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-12&to=2026-12-12')
            ->assertOk()
            ->json('data'))->keyBy('id');

        $this->assertSame('needs_reclean', $rows[$first->getKey()]['state']);
        $this->assertSame($again->getKey(), $rows[$first->getKey()]['reclean']['id']);
        $this->assertTrue($rows[$again->getKey()]['is_reclean']);
        $this->assertSame($first->getKey(), $rows[$again->getKey()]['reclean_of']['id']);
        $this->assertSame('scheduled', $rows[$again->getKey()]['state']);
    }

    public function test_work_that_is_not_a_turnover_stays_off_it(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $turnover = $this->turnoverFor($this->stay($property, '2026-12-08', '2026-12-12'));

        // A repair at the same flat, and a deep clean with no departure.
        $this->tasks->create(['kind' => TaskKind::Maintenance, 'title' => 'Fix the tap', 'property_id' => $property->getKey(), 'reservation_id' => $turnover->reservation_id, 'scheduled_start' => now()]);
        $this->tasks->create(['kind' => TaskKind::Cleaning, 'title' => 'Deep clean', 'property_id' => $property->getKey(), 'scheduled_start' => now()]);

        $ids = collect($this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-12&to=2026-12-12')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$turnover->getKey()], $ids);
    }

    public function test_a_member_limited_to_some_properties_sees_only_theirs_and_a_cleaner_is_refused(): void
    {
        $mine = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $other = $this->propertyIn($this->organization, 'Europe/Lisbon');
        $visible = $this->turnoverFor($this->stay($mine, '2026-12-08', '2026-12-12'));
        $hidden = $this->turnoverFor($this->stay($other, '2026-12-08', '2026-12-12'));
        $this->tasks->assign($hidden, $this->rita->getKey());

        $limited = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($mine->getKey());

        $response = $this->actingAsUser($limited, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-12&to=2026-12-12')
            ->assertOk();

        $this->assertSame([$visible->getKey()], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame(1, $response->json('meta.counts.total'));

        // Asking for the other property by name changes nothing.
        $this->assertSame([], $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-12&to=2026-12-12&property_ids[]='.$other->getKey())->json('data'));
        $this->getJson('/api/v1/operations/turnovers/schedule/'.$hidden->getKey())->assertForbidden();

        // A cleaner, even about their own clean.
        $this->actingAsUser($this->rita, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule')
            ->assertForbidden();
        $this->getJson('/api/v1/operations/turnovers/schedule/'.$hidden->getKey())->assertForbidden();
    }

    public function test_the_detail_has_the_checklist_by_room_the_media_and_the_reports(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $task = $this->turnoverFor($this->stay($property, '2026-12-08', '2026-12-12'));
        $this->tasks->assign($task, $this->rita->getKey());
        $this->tasks->attachChecklistItems($task, [
            ['label' => 'Wipe the hob', 'section' => 'Kitchen'],
            ['label' => 'Empty the fridge', 'section' => 'Kitchen', 'proof' => 'photo'],
            ['label' => 'Walkthrough video', 'section' => 'Staging / Final check', 'proof' => 'video'],
        ]);
        $task->checklistItems()->first()->forceFill(['status' => 'passed'])->save();
        $task->forceFill(['status' => TaskStatus::InProgress, 'started_at' => now()->subMinutes(35), 'issue_flagged_at' => now(), 'issue_summary' => 'Stain on the sofa'])->save();
        $photo = $this->photoOn($task, ['stage' => 'damage', 'caption' => 'Sofa stain']);
        $video = $this->photoOn($task, ['stage' => 'after', 'media_type' => TaskPhoto::VIDEO, 'mime_type' => 'video/mp4', 'duration_seconds' => 42]);
        TaskComment::query()->create(['organization_id' => $task->organization_id, 'task_id' => $task->getKey(), 'user_id' => $this->rita->getKey(), 'body' => 'Red wine on the left cushion.']);

        $detail = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule/'.$task->getKey())
            ->assertOk()
            ->json('data');

        $this->assertSame('issue_flagged', $detail['state']);
        $this->assertSame('Stain on the sofa', $detail['issue_summary']);
        $this->assertSame(['Kitchen', 'Staging / Final check'], array_column($detail['sections'], 'name'));
        $this->assertSame(['done' => 1, 'total' => 2], ['done' => $detail['sections'][0]['done'], 'total' => $detail['sections'][0]['total']]);
        $this->assertSame('photo', $detail['sections'][0]['items'][1]['proof']);
        $this->assertSame('video', $detail['sections'][1]['items'][0]['proof']);

        $media = collect($detail['media'])->keyBy('id');
        $this->assertSame('image', $media[$photo->getKey()]['media_type']);
        $this->assertSame('damage', $media[$photo->getKey()]['stage']);
        $this->assertSame('task-photos/'.$photo->getKey(), $media[$photo->getKey()]['href']);
        $this->assertSame('video', $media[$video->getKey()]['media_type']);
        $this->assertSame(42, $media[$video->getKey()]['duration_seconds']);
        $this->assertNull($media[$photo->getKey()]['maintenance_ticket']);
        $this->assertNull($media[$photo->getKey()]['damage_claim']);

        $this->assertSame('Red wine on the left cushion.', $detail['reports'][0]['body']);
        $this->assertSame('Rita Moss', $detail['reports'][0]['author']);
        $this->assertTrue($detail['can']['reassign']);
        $this->assertTrue($detail['can']['clear_issue']);
        $this->assertFalse($detail['can']['reclean']);
    }

    public function test_the_detail_shows_what_the_cleaner_reported_and_the_supplies_they_flagged(): void
    {
        $property = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Alfama Loft']);
        $task = $this->turnoverFor($this->stay($property, '2026-12-08', '2026-12-12'));
        $this->tasks->assign($task, $this->rita->getKey());

        $report = TurnoverReport::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'property_id' => $property->getKey(),
            'kind' => TurnoverReport::DAMAGE,
            'severity' => 'moderate',
            'summary' => 'Cracked bathroom tile',
            'details' => 'By the shower, about a hand wide.',
            'reported_by_id' => $this->rita->getKey(),
        ]);
        $evidence = $this->photoOn($task, ['stage' => 'damage', 'turnover_report_id' => $report->getKey()]);
        TurnoverSupplyFlag::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'property_id' => $property->getKey(),
            'item' => 'toilet_paper',
            'flagged_by_id' => $this->rita->getKey(),
        ]);
        TurnoverSupplyFlag::query()->create([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'property_id' => $property->getKey(),
            'item' => 'coffee',
            'flagged_by_id' => $this->rita->getKey(),
            'resolved_at' => now(),
            'resolved_by_id' => $this->manager->getKey(),
        ]);

        $detail = $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/operations/turnovers/schedule/'.$task->getKey())
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $detail['cleaner_reports']);
        $this->assertSame([
            'id' => $report->getKey(),
            'kind' => 'damage',
            'severity' => 'moderate',
            'summary' => 'Cracked bathroom tile',
            'details' => 'By the shower, about a hand wide.',
            'by' => 'Rita Moss',
            'media_ids' => [$evidence->getKey()],
        ], array_diff_key($detail['cleaner_reports'][0], ['created_at' => true, 'kind_label' => true]));
        $this->assertSame('Damage', $detail['cleaner_reports'][0]['kind_label']);

        $flags = collect($detail['supply_flags'])->keyBy('item');
        $this->assertSame('Rita Moss', $flags['toilet_paper']['by']);
        $this->assertNull($flags['toilet_paper']['resolved_at']);
        $this->assertNotNull($flags['coffee']['resolved_at']);
        $this->assertSame(1, $detail['supplies_open']);
        $this->assertTrue($detail['can']['resolve_supplies']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_turnovers(): void
    {
        $this->actingAsUser($this->manager, $this->organization);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/operations/turnovers/schedule?from=2026-12-07&to=2026-12-20')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->busyProperty('Europe/Lisbon', 0);
        $this->busyProperty('Pacific/Auckland', 1);
        $count();
        $few = $count();

        for ($i = 2; $i < 6; $i++) {
            $this->busyProperty($i % 2 === 0 ? 'Europe/Lisbon' : 'America/Los_Angeles', $i);
        }
        $many = $count();

        $this->assertSame($few, $many, 'Each turnover added queries to the schedule.');
    }

    private function busyProperty(string $timezone, int $offset): Property
    {
        $property = $this->propertyIn($this->organization, $timezone);
        $out = CarbonImmutable::parse('2026-12-10')->addDays($offset)->toDateString();

        $task = $this->turnoverFor($this->stay($property, '2026-12-01', $out));
        $this->stay($property, $out, CarbonImmutable::parse($out)->addDays(2)->toDateString());
        $this->tasks->assign($task, $this->rita->getKey());
        $this->tasks->attachChecklistItems($task, [['label' => 'Strip the beds', 'section' => 'Bedroom']]);
        $this->photoOn($task);

        return $property;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function photoOn(Task $task, array $attributes = []): TaskPhoto
    {
        return TaskPhoto::query()->create(array_merge([
            'organization_id' => $task->organization_id,
            'task_id' => $task->getKey(),
            'disk' => 'local',
            'path' => 'organizations/'.$task->organization_id.'/tasks/'.$task->getKey().'/'.uniqid('', true).'.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1200,
            'stage' => 'after',
            'uploaded_by_id' => $this->rita->getKey(),
        ], $attributes));
    }
}
