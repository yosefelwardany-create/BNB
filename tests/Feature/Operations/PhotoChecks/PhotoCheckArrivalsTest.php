<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\PhotoChecks;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\PhotoChecks\PhotoCheckArrivals;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\TestCase;

/**
 * A guest left Alfama Loft on 12 December, in Lisbon (UTC in winter). Whoever
 * comes next should not walk into an apartment nobody checked.
 */
class PhotoCheckArrivalsTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks();
    }

    public function test_a_same_day_arrival_is_warned_about_two_hours_ahead_and_again_when_due(): void
    {
        $this->arrival('2026-12-12');

        $this->at('12:55');
        $this->assertSame([], $this->warnings($this->host), 'The clean is still under way.');

        $this->at('13:05');
        $this->at('13:10');
        $ahead = $this->warnings($this->host);
        $this->assertSame(['Guest arrives at 15:00, not checked: Alfama Loft'], array_column($ahead, 'title'));
        $this->assertSame('It has had no photo check since the last guest left.', $ahead[0]['body']);
        $this->assertCount(1, $this->warnings($this->sam), 'The supervisor can go and check it.');
        $this->assertSame([], $this->warnings($this->rita));

        $this->at('15:01');
        $this->at('15:30');
        $this->assertSame('Guest may be here, not checked: Alfama Loft', $this->warnings($this->host)[1]['title']);
        $this->assertCount(2, $this->warnings($this->host));
    }

    public function test_an_empty_apartment_is_warned_about_earlier(): void
    {
        $this->arrival('2026-12-14');

        $this->at('09:05', '2026-12-13');
        $this->assertSame([], $this->warnings($this->host));

        $this->at('09:05', '2026-12-14');
        $this->assertCount(1, $this->warnings($this->host));
    }

    public function test_an_apartment_that_passed_is_left_alone_until_it_is_sent_back(): void
    {
        $this->arrival('2026-12-14');
        $check = $this->start();
        $this->at('10:00');
        $check->update(['status' => PhotoCheck::PASSED, 'finished_at' => now()]);

        $this->at('09:05', '2026-12-14');
        $this->assertSame([], $this->warnings($this->host));

        $again = $this->task->replicate(['reference', 'generation_key', 'completed_at']);
        $again->forceFill(['reference' => 'TSK-AGAIN', 'generated_by' => 'reclean', 'generation_key' => 'reclean:test', 'status' => 'assigned'])->save();
        $this->at('09:10', '2026-12-14');
        $this->assertSame(['It was sent back for a re-clean and has not been checked again.'], array_column($this->warnings($this->host), 'body'));
    }

    public function test_it_says_what_is_missing_and_opens_the_check(): void
    {
        $this->arrival('2026-12-12');
        $check = $this->start();
        $check->update(['status' => PhotoCheck::NEEDS_FIX]);

        $this->at('13:05');
        $warning = $this->warnings($this->host)[0];
        $this->assertSame('The photo check found things to put right, and they have not passed yet.', $warning['body']);
        $this->assertSame('/turnovers/photo-checks?check='.$check->getKey(), $warning['url']);
    }

    public function test_a_check_from_an_earlier_stay_does_not_count(): void
    {
        $this->start()->update(['status' => PhotoCheck::PASSED, 'finished_at' => now()]);
        $this->stay($this->property, '2026-12-14', '2026-12-16');
        $this->arrival('2026-12-16');

        $this->at('13:05', '2026-12-16');
        $this->assertSame(['It has had no photo check since the last guest left.'], array_column($this->warnings($this->host), 'body'));
    }

    public function test_nobody_is_warned_about_a_cancelled_arrival_or_with_the_check_off(): void
    {
        $arrival = $this->arrival('2026-12-12');
        $arrival->forceFill(['status' => 'cancelled'])->save();
        $this->at('13:05');

        $arrival->forceFill(['status' => 'confirmed'])->save();
        $this->standard->update(['is_active' => false]);
        $this->at('13:10');

        $this->assertSame([], $this->warnings($this->host));
    }

    /** Home asks about every arrival at once, and has to read each as the warning does. */
    public function test_many_arrivals_are_read_at_once_each_by_its_own_place(): void
    {
        $checked = $this->arrival('2026-12-12');
        $this->start()->update(['status' => PhotoCheck::PASSED, 'finished_at' => now()->addHour()]);

        // The same apartment again after that guest, and one where nothing is switched on.
        $later = $this->stay($this->property, '2026-12-14', '2026-12-16');
        $elsewhere = $this->stay($this->propertyIn($this->organization, 'Europe/Lisbon', ['name' => 'Baixa Studio']), '2026-12-12', '2026-12-13');
        $arrivals = Reservation::query()->with('property')->whereKey([$checked->getKey(), $later->getKey(), $elsewhere->getKey()])->get();

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $ready = app(PhotoCheckArrivals::class)->readiness($arrivals);
        $forThree = $queries;

        $this->assertSame([true, null], [$ready[$checked->getKey()]['watched'], $ready[$checked->getKey()]['problem']]);
        $this->assertSame([true, 'It has had no photo check since the last guest left.'], [$ready[$later->getKey()]['watched'], $ready[$later->getKey()]['problem']]);
        $this->assertSame($checked->getKey(), $ready[$later->getKey()]['last']->getKey());
        $this->assertSame([false, null], [$ready[$elsewhere->getKey()]['watched'], $ready[$elsewhere->getKey()]['problem']]);

        // And no more looks for more arrivals.
        foreach (range(1, 4) as $i) {
            $this->stay($this->property, "2026-12-1{$i}", '2026-12-20');
        }
        $many = Reservation::query()->with('property')->get();
        $queries = 0;
        app(PhotoCheckArrivals::class)->readiness($many);
        $this->assertLessThanOrEqual($forThree + 1, $queries);
    }

    public function test_it_is_on_the_schedule(): void
    {
        // Listing the schedule loads routes/schedule.php: in a full run
        // nothing else may have loaded it yet.
        Artisan::call('schedule:list');

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'photo-checks:warn-arrivals'));

        $this->assertNotNull($event, 'photo-checks:warn-arrivals is not on the schedule.');
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    private function arrival(string $day): Reservation
    {
        return $this->stay($this->property, $day, CarbonImmutable::parse($day)->addDays(2)->toDateString());
    }

    private function at(string $time, string $day = '2026-12-12'): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} {$time}", 'UTC'));
        $this->artisan('photo-checks:warn-arrivals')->assertSuccessful();
    }

    /** @return list<array<string, mixed>> */
    private function warnings(User $user): array
    {
        return Notification::query()->withoutGlobalScopes()->where('user_id', $user->getKey())->where('type', 'photo_check.arrival')->orderBy('id')->get()->toArray();
    }
}
