<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\CleanerPortal;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsCleanerPortal;
use Tests\TestCase;

/**
 * Low supplies, and an issue, damage or something left behind: one tap from
 * the cleaner, recorded against the turnover, and the host told in Habitat.
 */
class CleanerFlagsTest extends TestCase
{
    use BuildsCleanerPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPortal();
        $this->app->make(TaskService::class)->transitionTo($this->task, TaskStatus::InProgress);
    }

    public function test_a_low_supply_is_flagged_once_and_the_host_is_told(): void
    {
        $flag = $this->flag(['item' => 'toilet_paper'])
            ->assertCreated()
            ->assertJsonPath('already', false)
            ->assertJsonPath('data.item', 'toilet_paper')
            ->assertJsonPath('data.label', 'Toilet paper')
            ->json('data.id');

        // A second tap on the same chip is the same flag.
        $this->flag(['item' => 'toilet_paper', 'note' => 'Two rolls left'])
            ->assertOk()
            ->assertJsonPath('already', true)
            ->assertJsonPath('data.id', $flag)
            ->assertJsonPath('data.note', 'Two rolls left');

        $stored = TurnoverSupplyFlag::query()->sole();
        $this->assertSame($this->property->getKey(), $stored->property_id);
        $this->assertSame($this->rita->getKey(), $stored->flagged_by_id);

        $told = Notification::query()->where('type', 'task.supplies_low')->get();
        $this->assertSame([$this->host->getKey()], $told->pluck('user_id')->all());
        $this->assertSame('Low supplies: Alfama Loft · Toilet paper', $told->first()->title);
        $this->assertSame('/turnovers?task='.$this->task->getKey(), $told->first()->url);

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertJsonPath('data.0.counts.open_supply_flags', 1);
    }

    public function test_other_needs_a_note_and_an_unknown_item_is_refused(): void
    {
        $this->flag(['item' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->flag(['item' => 'champagne'])->assertUnprocessable()->assertJsonValidationErrors('item');
        $this->flag(['item' => 'other', 'note' => 'Light bulbs', 'photo' => $this->jpeg('shelf.jpg')])->assertCreated();

        $photo = TaskPhoto::query()->sole();
        $this->assertSame('supplies', $photo->stage);
        $this->assertSame(TurnoverSupplyFlag::query()->sole()->getKey(), $photo->supply_flag_id);
    }

    public function test_a_mistaken_tap_is_withdrawn_and_a_host_resolves_the_rest(): void
    {
        $towels = $this->flag(['item' => 'towels'])->json('data.id');
        $coffee = $this->flag(['item' => 'coffee'])->json('data.id');

        $this->actingAsUser($this->rita, $this->organization)
            ->deleteJson($this->portal($this->rita, '/'.$this->task->getKey().'/supplies/'.$towels))
            ->assertOk();
        $this->assertNotNull(TurnoverSupplyFlag::query()->findOrFail($towels)->resolved_at);

        $open = $this->actingAsUser($this->host, $this->organization)
            ->getJson('/api/v1/operations/supply-flags')
            ->assertOk()
            ->json('data');
        $this->assertSame([$coffee], array_column($open, 'id'));
        $this->assertSame('Alfama Loft', $open[0]['property']['name']);
        $this->assertSame('Rita Moss', $open[0]['flagged_by']['name']);

        $this->actingAsUser($this->host, $this->organization)
            ->postJson('/api/v1/operations/supply-flags/'.$coffee.'/resolve')
            ->assertOk()
            ->assertJsonPath('data.resolved_by.name', 'Nora Vale');

        $flag = TurnoverSupplyFlag::query()->findOrFail($coffee);
        $this->assertNotNull($flag->resolved_at);
        $this->assertSame($this->host->getKey(), $flag->resolved_by_id);

        // A cleaner cannot resolve a host's list.
        $this->actingAsUser($this->rita, $this->organization)
            ->postJson('/api/v1/operations/supply-flags/'.$coffee.'/resolve')
            ->assertForbidden();
    }

    public function test_a_host_limited_to_other_properties_neither_sees_nor_resolves_a_flag(): void
    {
        $id = $this->flag(['item' => 'towels'])->json('data.id');

        $elsewhere = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $elsewhere->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->propertyIn($this->organization, 'Europe/Lisbon')->getKey());

        $this->actingAsUser($elsewhere, $this->organization)
            ->getJson('/api/v1/operations/supply-flags')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAsUser($elsewhere, $this->organization)
            ->postJson('/api/v1/operations/supply-flags/'.$id.'/resolve')
            ->assertNotFound();
    }

    public function test_damage_is_reported_with_media_and_flags_the_turnover(): void
    {
        $report = $this->report([
            'kind' => 'damage',
            'severity' => 'major',
            'summary' => 'Cracked bathroom mirror',
            'details' => 'Crack across the lower left corner.',
            'client_key' => 'report-1',
            'media' => [$this->jpeg('mirror.jpg'), $this->mp4('mirror.mp4')],
            'durations' => [1 => 12],
        ])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'damage')
            ->assertJsonPath('data.severity', 'major')
            ->assertJsonCount(2, 'data.media')
            ->json('data');

        $task = $this->task->fresh();
        $this->assertNotNull($task->issue_flagged_at);
        $this->assertSame('Cracked bathroom mirror', $task->issue_summary);
        $this->assertSame('issue_flagged', $task->turnoverState()->value);
        // The cleaner keeps working.
        $this->assertSame(TaskStatus::InProgress, $task->status);

        $media = TaskPhoto::query()->where('turnover_report_id', $report['id'])->orderBy('created_at')->get();
        $this->assertSame(['damage', 'damage'], $media->pluck('stage')->all());
        $this->assertSame([TaskPhoto::IMAGE, TaskPhoto::VIDEO], $media->pluck('media_type')->sort()->values()->all());

        $told = Notification::query()->where('type', 'task.issue_reported')->sole();
        $this->assertSame($this->host->getKey(), $told->user_id);
        $this->assertSame('Damage reported: Alfama Loft · by Rita Moss', $told->title);
        $this->assertSame('Cracked bathroom mirror', $told->body);
        $this->assertSame('high', $told->priority);

        // A retry of the same report is the same report.
        $this->report([
            'kind' => 'damage',
            'severity' => 'major',
            'summary' => 'Cracked bathroom mirror',
            'client_key' => 'report-1',
            'media' => [$this->jpeg('mirror.jpg')],
        ])->assertOk()->assertJsonPath('data.id', $report['id']);

        $this->assertSame(1, TurnoverReport::query()->count());
        $this->assertSame(2, TaskPhoto::query()->count());
        $this->assertSame(1, Notification::query()->where('type', 'task.issue_reported')->count());

        $listed = $this->actingAsUser($this->host, $this->organization)
            ->getJson('/api/v1/operations/turnover-reports?task_id='.$this->task->getKey())
            ->assertOk()
            ->json('data');
        $this->assertSame([$report['id']], array_column($listed, 'id'));
        $this->assertCount(2, $listed[0]['media']);
    }

    public function test_something_left_behind_is_recorded_without_flagging_an_issue(): void
    {
        $this->report(['kind' => 'left_behind', 'summary' => 'Child’s blue scarf on the coat hook'])
            ->assertCreated()
            ->assertJsonPath('data.kind_label', 'Left behind');

        $this->assertNull($this->task->fresh()->issue_flagged_at);
        $this->assertSame('Left behind: Alfama Loft · by Rita Moss', Notification::query()->where('type', 'task.issue_reported')->sole()->title);
    }

    public function test_a_report_needs_a_summary_and_a_known_kind(): void
    {
        $this->report(['kind' => 'complaint', 'summary' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['kind', 'summary']);
    }

    private function flag(array $fields): TestResponse
    {
        return $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/supplies'), $fields, ['Accept' => 'application/json']);
    }

    private function report(array $fields): TestResponse
    {
        return $this->actingAsUser($this->rita, $this->organization)
            ->post($this->portal($this->rita, '/'.$this->task->getKey().'/reports'), $fields, ['Accept' => 'application/json']);
    }
}
