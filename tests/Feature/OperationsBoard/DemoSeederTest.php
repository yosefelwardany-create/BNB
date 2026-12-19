<?php

declare(strict_types=1);

namespace Tests\Feature\OperationsBoard;

use App\Domain\Messaging\Models\Message;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskAgent;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Organization\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\OperationsBoardDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\OperationsBoard\Concerns\BuildsOperationsBoard;
use Tests\TestCase;

/**
 * The demo board seeder: the real rules over the demo account's stays and
 * messages, three guest messages added once, nothing sent, and no other
 * account touched.
 */
class DemoSeederTest extends TestCase
{
    use BuildsOperationsBoard;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBoard();
    }

    protected function tearDown(): void
    {
        try {
            $this->assertNothingWentWrong();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_demo_board_is_the_rules_own_work_and_a_second_run_changes_nothing(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();

        // Another account, with a guest in a flat whose agent is on: not the demo.
        $other = $this->organization;
        $elsewhere = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($elsewhere), 'The shower is leaking.', read: false);

        $demo = $this->createOrganization(['name' => 'Demo Hospitality Group', 'slug' => 'demo-hospitality-group', 'base_currency' => 'EUR']);
        $alfama = $this->agentProperty('Alfama Terrace Apartment', 'Alma', organization: $demo);
        $baixa = $this->agentProperty('Baixa Riverside Two-Bed', 'Rio', organization: $demo);
        $estoril = $this->agentProperty('Estoril Garden House', null, enabled: false, organization: $demo);

        $staying = $this->stay($alfama, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($staying), 'That worked, thank you. One more thing - is there a late check-out on Sunday?', read: false);
        $arriving = $this->stay($baixa, '2027-03-12', '2027-03-15');
        $quiet = $this->stay($estoril, '2027-03-09', '2027-03-14', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($quiet), 'The heating is broken.', read: false);

        $outbound = Message::query()->where('direction', '!=', Message::INBOUND)->count();

        $this->seed(OperationsBoardDemoSeeder::class);

        $added = Message::query()->where('metadata->seeded_by', OperationsBoardDemoSeeder::MARK)->get();
        $this->assertCount(3, $added);
        $this->assertSame([Message::INBOUND], $added->pluck('direction')->unique()->values()->all());

        $cards = $this->botCards();
        $byCategory = $cards->keyBy(fn (Task $card): string => ($card->metadata['ops_bot']['purpose'] ?? '').':'.($card->metadata['ops_bot']['category'] ?? ''));

        $this->assertSame($staying->getKey(), $byCategory['issue:plumbing']->reservation_id);
        $this->assertSame($staying->getKey(), $byCategory['issue:wifi']->reservation_id);
        $this->assertSame($staying->getKey(), $byCategory['request:late_checkout']->reservation_id);
        $this->assertSame($arriving->getKey(), $byCategory['request:early_check_in']->reservation_id);
        $this->assertNotContains($estoril->getKey(), $cards->pluck('property_id')->all());

        // Every card has its bot on it, and every change says why and where from.
        foreach ($cards as $card) {
            $this->assertTrue(TaskAgent::query()->where('task_id', $card->getKey())->exists(), $card->title);
            $created = TaskChange::query()->where('task_id', $card->getKey())->where('action', TaskChange::CREATED)->sole();
            $this->assertSame(TaskChange::ACTOR_AGENT, $created->actor_type);
            $this->assertNotSame('', (string) $created->reason);
            $this->assertNotNull($created->source_url);
        }

        $changes = TaskChange::query()->count();

        $this->seed(OperationsBoardDemoSeeder::class);

        $this->assertSame(3, Message::query()->where('metadata->seeded_by', OperationsBoardDemoSeeder::MARK)->count());
        $this->assertCount($cards->count(), $this->botCards());
        $this->assertSame($changes, TaskChange::query()->count());

        // Nothing went to anybody, and the other account was left alone.
        $this->assertSame($outbound, Message::query()->where('direction', '!=', Message::INBOUND)->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        $this->assertSame(0, app(TenantContext::class)->runAs(
            Organization::query()->findOrFail($other->getKey()),
            fn (): int => Task::includingRemoved()->where('generated_by', CardActions::GENERATED_BY)->count(),
        ));
    }

    public function test_it_changes_nothing_without_a_demo_account(): void
    {
        $stay = $this->stay($this->property, '2027-03-08', '2027-03-13', ['status' => 'checked_in']);
        $this->guestWrites($this->thread($stay), 'The shower is leaking.', read: false);

        $this->seed(OperationsBoardDemoSeeder::class);

        $this->assertCount(0, $this->botCards());
        $this->assertSame(0, Message::query()->where('metadata->seeded_by', OperationsBoardDemoSeeder::MARK)->count());
    }
}
