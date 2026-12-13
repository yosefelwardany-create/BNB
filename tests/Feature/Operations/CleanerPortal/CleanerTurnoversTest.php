<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\CleanerPortal;

use App\Domain\Guests\Models\Guest;
use App\Domain\Locks\Models\AccessCode;
use App\Domain\Locks\Models\SmartLock;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\Team;
use App\Domain\Operations\Services\TaskService;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Operations\Concerns\BuildsCleanerPortal;
use Tests\TestCase;

/**
 * The cleaner's own turnovers: their work and nobody else's, with what they
 * need to get in, when to be out, who comes next and what to prepare, and
 * nothing about money, the guest's contact details or the inbox.
 */
class CleanerTurnoversTest extends TestCase
{
    use BuildsCleanerPortal;
    use RefreshDatabase;

    /** Keys a cleaner-facing payload must never carry, at any depth. */
    private const FORBIDDEN_KEYS = [
        'payout', 'payouts', 'price', 'prices', 'rate', 'rates', 'nightly_rate', 'total_price', 'total_amount',
        'totals', 'amount', 'amounts', 'fee', 'fees', 'currency', 'estimated_cost', 'actual_cost', 'cost',
        'email', 'phone', 'secondary_phone', 'messages', 'message', 'thread', 'threads', 'conversation',
        'owner', 'owners', 'owner_id', 'channel', 'channels', 'channel_reference', 'external_reservation_id',
        'external_confirmation_code', 'confirmation_code', 'last_name', 'guest_notes', 'internal_notes',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildPortal();
    }

    public function test_a_cleaner_sees_only_their_own_turnovers(): void
    {
        $omars = $this->cleanFor($this->omar, $this->localDate($this->property, 1));
        $unassigned = $this->turnoverFor($this->stay($this->property, '2026-12-01', $this->localDate($this->property, 2)));

        $ids = collect($this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$this->task->getKey()], $ids);
        $this->assertNotContains($omars->getKey(), $ids);
        $this->assertNotContains($unassigned->getKey(), $ids);

        // And another cleaner's turnover cannot be opened by its address.
        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '/'.$omars->getKey()))
            ->assertNotFound();
    }

    public function test_a_crews_clean_is_every_crew_members(): void
    {
        $team = Team::query()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'East crew',
        ]);
        $team->members()->attach($this->omar->membershipFor($this->organization)->getKey());

        $crewClean = $this->turnoverFor($this->stay($this->property, '2026-12-08', $this->localDate($this->property, 1)));
        $this->app->make(TaskService::class)->assign($crewClean, null, $team->getKey());

        $ids = collect($this->actingAsUser($this->omar, $this->organization)
            ->getJson($this->portal($this->omar))
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$crewClean->getKey()], $ids);
    }

    public function test_the_card_says_how_to_get_in_when_to_be_out_and_who_comes_next(): void
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Theo',
            'last_name' => 'Quill',
            'email' => 'theo.quill@example.test',
            'phone' => '+351 900 000 111',
        ]);
        $today = $this->localDate($this->property);
        $this->stay($this->property, $today, $this->localDate($this->property, 4), [
            'adults' => 2, 'children' => 1, 'check_in_time' => '14:00',
            'guest_notes' => 'Could you set up the sofa bed please? Card ending 4242 paid.',
        ], $guest);

        $lock = SmartLock::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'name' => 'Front door',
            'provider' => 'simulated',
        ]);
        AccessCode::query()->create([
            'organization_id' => $this->organization->getKey(),
            'smart_lock_id' => $lock->getKey(),
            'code' => '480913',
            'purpose' => AccessCode::CLEANER,
            'status' => AccessCode::ACTIVE,
            'is_simulated' => false,
            'valid_from' => now()->subHour(),
            'valid_until' => now()->addHours(10),
        ]);
        // A guest's code is never a cleaner's.
        AccessCode::query()->create([
            'organization_id' => $this->organization->getKey(),
            'smart_lock_id' => $lock->getKey(),
            'code' => '777001',
            'purpose' => AccessCode::GUEST,
            'status' => AccessCode::ACTIVE,
            'valid_from' => now()->subHour(),
            'valid_until' => now()->addDays(3),
        ]);

        $this->rebuildTask();

        $item = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertOk()
            ->json('data.0');

        $this->assertSame($today, $item['date']);
        $this->assertTrue($item['is_today']);
        $this->assertSame('Europe/Lisbon', $item['timezone']);
        $this->assertSame('Alfama Loft', $item['property']['name']);
        $this->assertStringContainsString('12 Rua Inventada', $item['property']['address']);
        $this->assertStringStartsWith('https://www.google.com/maps/search/?api=1&query=', $item['property']['map_url']);
        $this->assertSame('Lockbox left of the blue door. Park in bay 4.', $item['access']['notes']);
        $this->assertSame([['label' => 'Front door', 'code' => '480913', 'valid_from' => now()->subHour()->toIso8601String(), 'valid_until' => now()->addHours(10)->toIso8601String()]], $item['access']['codes']);

        $this->assertSame('Sam', $item['checkout']['guest_first_name']);
        $this->assertSame(2, $item['checkout']['guests']);
        $this->assertSame(CarbonImmutable::parse($today.' 11:00', 'Europe/Lisbon')->toIso8601String(), $item['checkout']['at']);

        $this->assertSame('Theo', $item['next_check_in']['guest_first_name']);
        $this->assertSame(3, $item['next_check_in']['guests']);
        $this->assertTrue($item['next_check_in']['same_day']);
        $this->assertTrue($item['next_check_in']['early']);
        $this->assertSame(CarbonImmutable::parse($today.' 14:00', 'Europe/Lisbon')->toIso8601String(), $item['next_check_in']['at']);
        $this->assertSame(180, $item['window']['minutes']);
        $this->assertFalse($item['window']['tight']);

        $notes = collect($item['prep_notes'])->pluck('text')->all();
        $this->assertContains('Extra bed requested', $notes);
        $this->assertNotContains('Card ending 4242 paid.', $notes);

        $this->assertSame('scheduled', $item['state']);
        $this->assertSame('Scheduled', $item['state_label']);
        $this->assertSame('sky', $item['state_colour']);
        $this->assertSame(['done' => 0, 'total' => 0], $item['checklist']);
        $this->assertTrue($item['actions']['accept']);
        $this->assertTrue($item['actions']['start']);
    }

    public function test_no_money_contact_details_or_inbox_reach_a_cleaner_at_any_depth(): void
    {
        $guest = Guest::query()->create([
            'organization_id' => $this->organization->getKey(),
            'first_name' => 'Ines',
            'last_name' => 'Okafor-Brandt',
            'email' => 'ines.private@example.test',
            'phone' => '+351 911 222 333',
        ]);
        $today = $this->localDate($this->property);
        $this->stay($this->property, $today, $this->localDate($this->property, 2), [
            'security_deposit' => 987654, 'external_reservation_id' => 'HMQZXWV876543',
            'internal_notes' => 'Owner wants payout split. Call +351 911 222 333.',
        ], $guest);
        $this->rebuildTask();
        $this->task->forceFill(['estimated_cost' => 4500, 'actual_cost' => 5100, 'currency' => 'EUR'])->save();
        $this->checklist($this->task, [['label' => 'Strip the beds', 'section' => 'Bedroom']]);
        TaskPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'task_id' => $this->task->getKey(),
            'disk' => 'local',
            'path' => 'x/y.jpg',
            'mime_type' => 'image/jpeg',
            'stage' => 'before',
            'uploaded_by_id' => $this->rita->getKey(),
        ]);

        foreach ([$this->portal($this->rita), $this->portal($this->rita, '/'.$this->task->getKey())] as $url) {
            $response = $this->actingAsUser($this->rita, $this->organization)->getJson($url)->assertOk();

            $this->assertNoForbiddenKeys($response->json());

            $raw = $response->getContent();
            foreach (['Okafor-Brandt', 'ines.private@example.test', '911 222 333', '987654', 'HMQZXWV876543', 'payout', 'Rivers', 'sam.rivers'] as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, (string) $raw, "Leaked [{$secret}] at {$url}");
            }
        }
    }

    public function test_the_window_defaults_to_today_and_the_next_fortnight_and_is_capped(): void
    {
        $later = $this->cleanFor($this->rita, $this->localDate($this->property, 14));
        $tooLate = $this->cleanFor($this->rita, $this->localDate($this->property, 16));
        $yesterday = $this->cleanFor($this->rita, $this->localDate($this->property, -1));

        $response = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($later->getKey(), $ids);
        $this->assertContains($yesterday->getKey(), $ids);
        $this->assertNotContains($tooLate->getKey(), $ids);
        $this->assertSame('2026-12-12', $response->json('meta.today'));

        // In time order.
        $this->assertSame([$yesterday->getKey(), $this->task->getKey(), $later->getKey()], $ids);

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['from' => '2026-12-01', 'to' => '2027-02-15']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $month = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertOk();
        $this->assertContains($tooLate->getKey(), collect($month->json('data'))->pluck('id')->all());
    }

    public function test_an_end_without_a_start_counts_from_yesterday_and_is_still_capped(): void
    {
        $tooLate = $this->cleanFor($this->rita, $this->localDate($this->property, 16));

        $response = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['to' => '2026-12-31']))
            ->assertOk();
        $this->assertSame('2026-12-11', $response->json('meta.from'));
        $this->assertSame('2026-12-31', $response->json('meta.to'));
        $this->assertContains($tooLate->getKey(), collect($response->json('data'))->pluck('id')->all());

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['to' => '2027-06-30']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['to' => '2026-12-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '', ['from' => '2026-12-20', 'to' => '2026-12-10']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_the_detail_groups_the_checklist_by_room_with_the_proof_each_item_asks_for(): void
    {
        $this->checklist($this->task, [
            ['label' => 'Empty the dishwasher', 'section' => 'Kitchen'],
            ['label' => 'Photo of the kitchen', 'section' => 'Kitchen', 'proof' => 'photo'],
            ['label' => 'Walkthrough video', 'section' => 'Final check', 'proof' => 'video'],
        ]);

        $detail = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita, '/'.$this->task->getKey()))
            ->assertOk()
            ->json('data');

        $this->assertSame(['Kitchen', 'Final check'], collect($detail['checklist']['sections'])->pluck('name')->all());
        $kitchen = $detail['checklist']['sections'][0]['items'];
        $this->assertSame([null, 'photo'], array_column($kitchen, 'proof'));
        $this->assertSame([true, false], array_column($kitchen, 'proof_met'));
        $this->assertSame('video', $detail['checklist']['sections'][1]['items'][0]['proof']);
        $this->assertSame(['done' => 0, 'total' => 3], ['done' => $detail['checklist']['done'], 'total' => $detail['checklist']['total']]);
        $this->assertSame([], $detail['media']);
        $this->assertSame([], $detail['supply_flags']);
        $this->assertSame([], $detail['reports']);
        $this->assertNotEmpty($detail['blockers']);
        $this->assertSame(12, $detail['limits']['image_max_mb']);
        $this->assertSame(100, $detail['limits']['video_max_mb']);
        $this->assertSame(600, $detail['limits']['video_max_seconds']);
    }

    public function test_the_list_costs_a_fixed_number_of_queries(): void
    {
        foreach (range(1, 3) as $offset) {
            $task = $this->cleanFor($this->rita, $this->localDate($this->property, $offset));
            $this->checklist($task, [['label' => 'Strip the beds'], ['label' => 'Towels']]);
        }

        $count = function (): int {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->actingAsUser($this->rita, $this->organization)->getJson($this->portal($this->rita))->assertOk();
            $queries = count(\DB::getQueryLog());
            \DB::disableQueryLog();

            return $queries;
        };

        // The first request also warms the permission cache.
        $count();
        $few = $count();

        foreach (range(4, 8) as $offset) {
            $task = $this->cleanFor($this->rita, $this->localDate($this->property, $offset));
            $this->checklist($task, [['label' => 'Strip the beds']]);
        }

        $this->assertSame($few, $count());
    }

    public function test_somebody_without_task_access_is_refused(): void
    {
        $accountant = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);

        $this->actingAsUser($accountant, $this->organization)
            ->getJson($this->portal($accountant))
            ->assertForbidden();
    }

    public function test_a_cancelled_clean_says_so_and_offers_nothing_to_do(): void
    {
        $this->app->make(TaskService::class)->transitionTo($this->task, TaskStatus::Cancelled, 'Booking cancelled');

        $item = $this->actingAsUser($this->rita, $this->organization)
            ->getJson($this->portal($this->rita))
            ->assertOk()
            ->json('data.0');

        $this->assertSame('cancelled', $item['state']);
        $this->assertSame(['accept' => false, 'start' => false, 'mark_ready' => false], $item['actions']);
    }

    /** The clean was scheduled before the next stay existed; schedule it again. */
    private function rebuildTask(): void
    {
        $this->app->make(TurnoverScheduler::class)->rescheduleFor($this->task->reservation()->firstOrFail());
        $this->task = $this->task->fresh();
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function assertNoForbiddenKeys(array $payload, string $path = ''): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains(strtolower($key), self::FORBIDDEN_KEYS, "Forbidden key [{$path}{$key}] in a cleaner payload.");
            }

            if (is_array($value)) {
                $this->assertNoForbiddenKeys($value, $path.$key.'.');
            }
        }
    }
}
