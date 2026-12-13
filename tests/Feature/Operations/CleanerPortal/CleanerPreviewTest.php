<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\CleanerPortal;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\TaskChecklistItem;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\Concerns\BuildsCleanerPortal;
use Tests\TestCase;

/**
 * "View as cleaner": a host sees exactly what one cleaner sees, through the
 * same code, and can change nothing while doing it. A sample cleaner is a
 * made-up day that never touches the database.
 */
class CleanerPreviewTest extends TestCase
{
    use BuildsCleanerPortal;
    use RefreshDatabase;

    private const PREVIEW_ONLY = 'Preview only: nothing is changed while viewing as a cleaner.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPortal();
    }

    public function test_a_host_sees_exactly_what_the_cleaner_sees(): void
    {
        $this->checklist($this->task, [['label' => 'Strip the beds', 'section' => 'Bedroom']]);
        $omars = $this->cleanFor($this->omar, $this->localDate($this->property, 1));

        $asRita = $this->actingAsUser($this->rita, $this->organization)->getJson($this->portal($this->rita))->assertOk()->json('data');
        $preview = $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '', ['view_as' => $this->rita->getKey()]))
            ->assertOk()
            ->assertJsonPath('meta.preview.kind', 'cleaner')
            ->assertJsonPath('meta.preview.name', 'Rita Moss')
            ->assertJsonPath('meta.cleaner.first_name', 'Rita');

        $this->assertSame($asRita, $preview->json('data'));
        $this->assertNotContains($omars->getKey(), collect($preview->json('data'))->pluck('id')->all());

        $detail = $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '/'.$this->task->getKey(), ['view_as' => $this->rita->getKey()]))
            ->assertOk();
        $this->assertSame('Strip the beds', $detail->json('data.checklist.sections.0.items.0.label'));

        // Omar's clean is not reachable through Rita's eyes.
        $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '/'.$omars->getKey(), ['view_as' => $this->rita->getKey()]))
            ->assertNotFound();
    }

    public function test_every_change_is_refused_while_previewing(): void
    {
        $this->checklist($this->task, [['label' => 'Strip the beds']]);
        $item = TaskChecklistItem::query()->sole();
        $base = '/'.$this->task->getKey();
        $query = ['view_as' => $this->rita->getKey()];
        // Setting up Rita's turnover already told her it is hers; previewing
        // must add nothing to that.
        $noticesBefore = Notification::query()->count();

        $writes = [
            ['postJson', $base.'/accept'],
            ['postJson', $base.'/start'],
            ['postJson', $base.'/ready'],
            ['patchJson', $base.'/checklist/'.$item->getKey()],
            ['postJson', $base.'/media'],
            ['postJson', $base.'/supplies'],
            ['postJson', $base.'/reports'],
        ];

        foreach ($writes as [$method, $path]) {
            $this->actingAsUser($this->host, $this->organization)
                ->{$method}($this->portal($this->host, $path, $query), ['status' => 'passed', 'item' => 'towels'])
                ->assertForbidden()
                ->assertJsonFragment(['message' => self::PREVIEW_ONLY]);
        }

        // In the body rather than the address, too.
        $this->actingAsUser($this->host, $this->organization)
            ->postJson($this->portal($this->host, $base.'/start'), ['view_as' => 'sample'])
            ->assertForbidden()
            ->assertJsonFragment(['message' => self::PREVIEW_ONLY]);

        $this->assertSame(TaskStatus::Assigned, $this->task->fresh()->status);
        $this->assertSame('pending', $item->fresh()->status);
        $this->assertSame($noticesBefore, Notification::query()->count());
    }

    public function test_a_cleaner_can_never_look_through_somebody_elses_eyes(): void
    {
        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['view_as' => $this->omar->getKey()]))
            ->assertForbidden();

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['view_as' => 'sample']))
            ->assertForbidden();

        // Seeing every task is not enough: previewing is for who assigns them.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)
            ->getJson($this->portal($agent, '', ['view_as' => $this->rita->getKey()]))
            ->assertForbidden();
    }

    public function test_only_a_cleaner_in_this_organisation_can_be_previewed(): void
    {
        $elsewhere = $this->createOrganization();
        $strangerCleaner = $this->createUser($elsewhere, [RoleRegistry::CLEANER]);
        $this->actingForOrganization($this->organization);

        foreach (['01JUNKNOWNUSER00000000000000', $strangerCleaner->getKey(), $this->host->getKey()] as $id) {
            $this->actingAsUser($this->host, $this->organization)
                ->getJson($this->portal($this->host, '', ['view_as' => $id]))
                ->assertNotFound();
        }

        // A cleaner who has left is not somebody to preview either.
        $this->omar->membershipFor($this->organization)->forceFill(['status' => 'suspended'])->save();
        $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '', ['view_as' => $this->omar->getKey()]))
            ->assertNotFound();
    }

    public function test_a_restricted_host_previews_only_within_their_own_properties(): void
    {
        $other = $this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Graça Flat']);
        $elsewhere = $this->cleanFor($this->rita, $this->localDate($other, 1), $other);

        $host = $this->createUser($this->organization, [RoleRegistry::OPERATIONS_MANAGER]);
        $membership = $host->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($this->property->getKey());

        $ids = collect($this->actingAsUser($host, $this->organization)
            ->getJson($this->portal($host, '', ['view_as' => $this->rita->getKey()]))
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$this->task->getKey()], $ids);
        $this->assertNotContains($elsewhere->getKey(), $ids);
    }

    public function test_a_sample_cleaner_is_a_made_up_day_that_never_reads_the_database(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '', ['view_as' => 'sample']))
            ->assertOk()
            ->assertJsonPath('meta.preview.kind', 'sample');

        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        foreach (['tasks', 'properties', 'reservations', 'guests', 'task_checklist_items', 'access_codes'] as $table) {
            $this->assertDoesNotMatchRegularExpression('/\b(from|join)\s+"?'.$table.'"?/i', $queries, "The sample read [{$table}].");
        }

        $data = $response->json('data');
        $this->assertGreaterThanOrEqual(2, count($data));
        $this->assertLessThanOrEqual(3, count($data));
        $this->assertNotContains($this->task->getKey(), array_column($data, 'id'));
        $this->assertTrue(collect($data)->contains(fn (array $item): bool => $item['next_check_in']['same_day'] ?? false));
        $this->assertTrue(collect($data)->every(fn (array $item): bool => str_starts_with($item['id'], 'sample-')));

        $detail = $this->actingAsUser($this->host, $this->organization)
            ->getJson($this->portal($this->host, '/'.$data[0]['id'], ['view_as' => 'sample']))
            ->assertOk()
            ->json('data');

        $this->assertGreaterThanOrEqual(2, count($detail['checklist']['sections']));
        $proofs = collect($detail['checklist']['sections'])->flatMap(fn (array $section): array => array_column($section['items'], 'proof'))->filter()->values()->all();
        $this->assertContains('photo', $proofs);
        $this->assertContains('video', $proofs);
    }
}
