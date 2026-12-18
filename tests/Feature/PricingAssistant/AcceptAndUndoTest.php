<?php

declare(strict_types=1);

namespace Tests\Feature\PricingAssistant;

use App\Domain\Channels\Jobs\PushChannelChanges;
use App\Domain\Pricing\Assistant\Wording;
use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Accepting the suggestions a person ticked, and undoing a batch.
 *
 * Accept writes through the same calendar service as a hand edit, so the
 * floor is checked and the channels are marked exactly as for a person's
 * change (and only through the sync that already exists). Undo puts back
 * exactly what was there before, "no manual price" included.
 */
class AcceptAndUndoTest extends TestCase
{
    use PricingAssistantFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPricingAssistant();
    }

    public function test_accept_applies_only_the_selected_suggestions_as_a_hand_edit_would(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $gap = $this->firstOfKind($run, 'gap_night');
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $weekend = $this->firstOfKind($run, 'weekend_adjustment');

        $this->assertNotNull($gap);
        $this->assertNotNull($lastMinute);
        $this->assertNotNull($weekend);

        Queue::fake();

        $batch = $this->accept($run, [$gap['id'], $lastMinute['id']])->assertCreated()->json('data');
        $count = count($gap['changes']) + count($lastMinute['changes']);

        $this->assertSame('applied', $batch['status']);
        $this->assertSame($count, $batch['changes_count']);
        $this->assertSame("{$count} changes on 1 property", $batch['summary']);
        $this->assertTrue($batch['can_undo']);
        $this->assertNull($batch['undo_blocked_reason']);
        $this->assertSame($this->manager->getKey(), $batch['created_by']['id']);
        $this->assertSame([$gap['id'], $lastMinute['id']], array_column($batch['suggestions'], 'id'));
        $this->assertCount($count, $batch['changes']);

        $dates = [];

        foreach ([...$gap['changes'], ...$lastMinute['changes']] as $change) {
            $night = $this->night($change['date']);
            $dates[] = $change['date'];

            if ($change['type'] === 'nightly_price') {
                $this->assertSame((int) round($change['to'] * 100), $night['rate_override']);
            } else {
                $this->assertSame($change['to'], $night['minimum_nights']);
            }
        }

        // The Pricing page shows the new price as the night's manual price.
        $first = $lastMinute['changes'][0];
        $row = $this->pricingPageNight($first['date']);
        $this->assertSame((int) round($first['to'] * 100), $row['override']['amount']);
        $this->assertSame((int) round($first['to'] * 100), $row['current']['amount']);

        // The suggestion left unticked changed nothing.
        foreach ($weekend['changes'] as $change) {
            $this->assertNull($this->night($change['date']));
        }

        // Marked for the channels and the push asked for, as for a hand edit;
        // nothing is sent to any channel from here.
        $this->mapping->refresh();
        $this->assertTrue($this->mapping->rates_dirty);
        $this->assertSame(min($dates), $this->mapping->dirty_from->toDateString());
        $this->assertSame(max($dates), $this->mapping->dirty_to->toDateString());
        Queue::assertPushed(PushChannelChanges::class);
        Http::assertNothingSent();
    }

    public function test_nothing_is_applied_when_a_price_moved_since_the_suggestions(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $gap = $this->firstOfKind($run, 'gap_night');
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $moved = $lastMinute['changes'][0];

        $this->byHand($moved['date'], $moved['date'], ['rate_override' => 12000]);
        $this->mapping->refresh()->forceFill(['rates_dirty' => false, 'availability_dirty' => false])->save();
        Queue::fake();

        $response = $this->accept($run, [$gap['id'], $lastMinute['id']])
            ->assertStatus(409)
            ->assertJsonPath('can_force', false);

        $this->assertContains(
            sprintf('%s at Harbour Flat: the price is now 120.00 EUR, not %s as shown.', Wording::day($moved['date']), Wording::money((int) round($moved['from'] * 100), 'EUR')),
            $response->json('conflicts'),
        );

        // Nothing at all was written, not even the suggestion that still matched.
        foreach ($gap['changes'] as $change) {
            $this->assertNull($this->night($change['date']));
        }

        $this->assertSame(12000, $this->night($moved['date'])['rate_override']);
        $this->assertSame(0, PricingAssistantBatch::query()->count());
        $this->assertFalse($this->mapping->fresh()->rates_dirty);
        Queue::assertNotPushed(PushChannelChanges::class);
    }

    public function test_a_night_booked_since_the_suggestions_is_refused(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $date = $lastMinute['changes'][0]['date'];

        $this->stay($this->listing, CarbonImmutable::parse($date), 1, 0);

        $this->accept($run, [$lastMinute['id']])
            ->assertStatus(409)
            ->assertJsonFragment(['conflicts' => [sprintf('%s at Harbour Flat has been booked or closed since.', Wording::day($date))]]);

        $this->assertSame(0, PricingAssistantBatch::query()->count());
    }

    public function test_accept_checks_what_it_is_given(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $id = $run['suggestions'][0]['id'];

        $this->accept($run, [])->assertStatus(422)->assertJsonValidationErrors('suggestion_ids');
        $this->accept($run, ['s_000000000000'])->assertStatus(422)->assertJsonValidationErrors('suggestion_ids');

        $this->accept(['run_id' => '01JUNKNOWNRUN000000000000X'], [$id])
            ->assertStatus(422)
            ->assertJsonPath('errors.run_id.0', 'These suggestions are no longer available. Ask the pricing bot for fresh ones.');

        // Runs are personal: someone else may not accept this one.
        $colleague = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->accept($run, [$id], $colleague)->assertStatus(422)->assertJsonValidationErrors('run_id');

        $this->assertSame(0, PricingAssistantBatch::query()->count());
    }

    public function test_who_may_accept(): void
    {
        $this->bookHistory();

        // Reading is allowed; changing prices is not.
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $run = $this->suggest($reader);
        $this->accept($run, [$run['suggestions'][0]['id']], $reader)->assertForbidden();

        // Prices, but not the Pricing page's settings.
        $editor = $this->userWithPermissions(['revenue.view', 'calendar.update', 'listings.update']);
        $run = $this->suggest($editor);
        $setting = $this->firstOfKind($run, 'setting');
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');

        $this->accept($run, [$setting['id'], $lastMinute['id']], $editor)->assertForbidden();
        $this->assertSame(0, PricingAssistantBatch::query()->count());
        $this->assertNull($this->night($lastMinute['changes'][0]['date']));

        $this->accept($run, [$lastMinute['id']], $editor)->assertCreated();

        // A person whose access was narrowed to other properties since.
        [$other] = $this->pricedProperty('Other Flat');
        $run = $this->suggest();
        $membership = $this->manager->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->app->make(AccessControl::class)->flushMemo();

        $this->accept($run, [$this->firstOfKind($run, 'gap_night')['id']])->assertForbidden();
        $this->assertSame(1, PricingAssistantBatch::query()->count());
    }

    public function test_a_settings_suggestion_is_saved_like_the_pricing_page_saves_it(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $setting = $this->firstOfKind($run, 'setting');

        $this->assertSame('minimum_nightly_rate', $setting['changes'][0]['key']);
        $this->assertNull($setting['changes'][0]['from']);
        $this->assertFalse(PropertyPricing::query()->where('property_id', $this->property->getKey())->exists());

        $this->accept($run, [$setting['id']])->assertCreated();

        $settings = PropertyPricing::for($this->property);
        $this->assertSame((int) round($setting['changes'][0]['to'] * 100), (int) $settings->minimum_nightly_rate);
        $this->assertSame($this->manager->getKey(), $settings->updated_by_id);

        $page = $this->actingAsUser($this->manager, $this->organization)
            ->getJson("/api/v1/pricing/properties/{$this->property->getKey()}")
            ->assertOk()
            ->json('data.settings');
        $this->assertSame((int) round($setting['changes'][0]['to'] * 100), $page['minimum_nightly_rate']['amount']);
    }

    public function test_one_batch_can_change_several_properties_and_undo_them_together(): void
    {
        [$second, $secondListing] = $this->pricedProperty('Garden House');
        $this->bookHistory();
        $this->bookHistory($secondListing);

        $run = $this->suggest(propertyIds: [$this->property->getKey(), $second->getKey()]);
        $picked = [];

        foreach ([$this->property, $second] as $property) {
            $suggestion = collect($run['suggestions'])->first(
                fn (array $item): bool => $item['property_id'] === $property->getKey() && $item['kind'] === 'last_minute_discount',
            );
            $this->assertNotNull($suggestion, $property->name);
            $picked[] = $suggestion;
        }

        $batch = $this->accept($run, array_column($picked, 'id'))->assertCreated()->json('data');
        $this->assertStringEndsWith('on 2 properties', $batch['summary']);

        foreach ($picked as $index => $suggestion) {
            $listing = $index === 0 ? $this->listing : $secondListing;

            foreach ($suggestion['changes'] as $change) {
                $this->assertSame((int) round($change['to'] * 100), $this->night($change['date'], $listing)['rate_override']);
            }
        }

        $this->undo($batch['id'])->assertOk()->assertJsonPath('data.status', 'undone');

        foreach ($picked as $index => $suggestion) {
            $listing = $index === 0 ? $this->listing : $secondListing;

            foreach ($suggestion['changes'] as $change) {
                $this->assertNull($this->night($change['date'], $listing), $change['date']);
            }
        }

        Http::assertNothingSent();
    }

    public function test_undo_puts_back_exactly_what_was_there(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $gap = $this->firstOfKind($run, 'gap_night');
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $setting = $this->firstOfKind($run, 'setting');

        // A minimum stay a person set on one discounted night: its row
        // exists before, with no manual price on it.
        $kept = $lastMinute['changes'][1]['date'];
        $this->byHand($kept, $kept, ['minimum_nights' => 3]);
        $run = $this->suggest();
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $gap = $this->firstOfKind($run, 'gap_night');
        $setting = $this->firstOfKind($run, 'setting');

        $before = [];

        foreach ([...$gap['changes'], ...$lastMinute['changes']] as $change) {
            $before[$change['date']] = $this->night($change['date']);
        }

        $batch = $this->accept($run, [$gap['id'], $lastMinute['id'], $setting['id']])->assertCreated()->json('data');
        $this->assertSame(['rate_override' => (int) round($lastMinute['changes'][1]['to'] * 100), 'minimum_nights' => 3], $this->night($kept));

        // As if the push the accept queued had gone out: the flags are clear
        // and its unique lock released.
        $this->mapping->refresh()->forceFill(['rates_dirty' => false, 'availability_dirty' => false])->save();
        Cache::lock(UniqueLock::getKey(new PushChannelChanges($this->mapping->channel_account_id)))->forceRelease();
        Queue::fake();

        $undone = $this->undo($batch['id'])->assertOk()->json('data');

        $this->assertSame('undone', $undone['status']);
        $this->assertSame($this->manager->getKey(), $undone['undone_by']['id']);
        $this->assertNotNull($undone['undone_at']);
        $this->assertFalse($undone['can_undo']);
        $this->assertSame('Already undone.', $undone['undo_blocked_reason']);
        $this->assertFalse($undone['undo_forced']);

        // Every night as it was: no row where there was none, and the
        // person's minimum stay kept with no manual price on it.
        foreach ($before as $date => $night) {
            $this->assertSame($night, $this->night($date), $date);
        }

        $this->assertSame(['rate_override' => null, 'minimum_nights' => 3], $this->night($kept));

        // The settings were never saved before, so there is no row again.
        $this->assertFalse(PropertyPricing::query()->where('property_id', $this->property->getKey())->exists());

        $row = $this->pricingPageNight($lastMinute['changes'][0]['date']);
        $this->assertNull($row['override']);
        $this->assertSame(10000, $row['current']['amount']);

        // The channels hear about the undo the same way.
        $this->assertTrue($this->mapping->fresh()->rates_dirty);
        Queue::assertPushed(PushChannelChanges::class);
        Http::assertNothingSent();

        // Once only.
        $this->undo($batch['id'])->assertStatus(422)->assertJsonPath('errors.batch.0', 'This batch was already undone.');
    }

    public function test_undo_restores_settings_that_existed_exactly(): void
    {
        $this->bookHistory();

        $settings = PropertyPricing::for($this->property);
        $settings->forceFill([
            'mode' => PropertyPricing::MODE_SUGGEST,
            'fixed_costs_per_night' => 2500,
            'strategies' => ['gap_fill' => ['enabled' => false], 'weekday_premiums' => ['enabled' => true, 'friday' => 12]],
        ])->save();
        $before = PropertyPricing::query()->where('property_id', $this->property->getKey())->firstOrFail()->getAttributes();

        $run = $this->suggest();
        $settingsSuggestions = array_values(array_filter($run['suggestions'], fn (array $s): bool => $s['kind'] === 'setting'));
        $keys = array_map(fn (array $s): string => $s['changes'][0]['key'], $settingsSuggestions);

        $this->assertContains('strategies.gap_fill.enabled', $keys);

        $batch = $this->accept($run, array_column($settingsSuggestions, 'id'))->assertCreated()->json('data');
        $this->assertTrue(PropertyPricing::for($this->property)->strategyConfig()['gap_fill']['enabled']);

        $this->undo($batch['id'])->assertOk();

        $after = PropertyPricing::query()->where('property_id', $this->property->getKey())->firstOrFail()->getAttributes();

        foreach (['mode', 'currency', 'minimum_nightly_rate', 'fixed_costs_per_night', 'updated_by_id'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }

        $this->assertEquals(json_decode((string) $before['strategies'], true), json_decode((string) $after['strategies'], true));
    }

    public function test_a_later_batch_on_the_same_nights_must_be_undone_first(): void
    {
        // Monday stays booked six days ahead: a six-night last-minute window,
        // 15% off the next three nights and 10% off the three after.
        $this->bookHistory(lateLead: 6);
        $first = $this->suggest();
        $tenOff = collect($first['suggestions'])->first(fn (array $s): bool => $s['kind'] === 'last_minute_discount' && str_contains($s['title'], '10% off'));
        $this->assertNotNull($tenOff);
        $this->assertSame('2026-03-05', $tenOff['changes'][0]['date']);
        $a = $this->accept($first, [$tenOff['id']])->assertCreated()->json('data');

        // Two days on, 5 and 6 Mar are close enough for 15% off: of their
        // usual price, so from 90 to 85, not on top of the 10%.
        $this->travel(2)->days();
        $second = $this->suggest();
        $fifteenOff = collect($second['suggestions'])->first(fn (array $s): bool => $s['kind'] === 'last_minute_discount' && str_contains($s['title'], '15% off'));
        $this->assertNotNull($fifteenOff);
        $this->assertSame(
            [['2026-03-04', 100.0, 85.0], ['2026-03-05', 90.0, 85.0], ['2026-03-06', 90.0, 85.0]],
            array_map(fn (array $c): array => [$c['date'], (float) $c['from'], (float) $c['to']], $fifteenOff['changes']),
        );
        $b = $this->accept($second, [$fifteenOff['id']])->assertCreated()->json('data');

        // History: newest first, and the earlier batch blocked by the later.
        $history = $this->actingAsUser($this->manager, $this->organization)->getJson('/api/v1/pricing/assistant/batches')->assertOk()->json('data');
        $this->assertSame([$b['id'], $a['id']], array_column($history, 'id'));
        $this->assertTrue($history[0]['can_undo']);
        $this->assertFalse($history[1]['can_undo']);
        $this->assertStringContainsString('Undo that one first.', $history[1]['undo_blocked_reason']);

        // Not even with force.
        $this->undo($a['id'], force: true)->assertStatus(409)->assertJsonPath('can_force', false);
        $this->assertSame(8500, $this->night('2026-03-05')['rate_override']);

        // The later one first: back to the earlier batch's price, exactly,
        // and no manual price where there was none.
        $this->undo($b['id'])->assertOk();
        $this->assertNull($this->night('2026-03-04'));
        $this->assertSame(9000, $this->night('2026-03-05')['rate_override']);
        $this->assertSame(9000, $this->night('2026-03-06')['rate_override']);

        // Then the earlier one, two days later: the nights still ahead lose
        // the manual price again; the night already past is left alone.
        $this->travel(2)->days();
        $undone = $this->undo($a['id'])->assertOk()->json('data');

        $this->assertNull($this->night('2026-03-06'));
        $this->assertNull($this->night('2026-03-07'));
        $this->assertSame(9000, $this->night('2026-03-05')['rate_override']);
        $this->assertSame(['Thu 5 Mar at Harbour Flat is in the past, so it was left as it is.'], $undone['undo_notes']);
    }

    public function test_a_change_made_by_hand_since_blocks_undo_unless_forced(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $lastMinute = $this->firstOfKind($run, 'last_minute_discount');
        $batch = $this->accept($run, [$lastMinute['id']])->assertCreated()->json('data');
        [$first, $second] = $lastMinute['changes'];

        $this->byHand($second['date'], $second['date'], ['rate_override' => 9500]);

        $this->undo($batch['id'])
            ->assertStatus(409)
            ->assertJsonPath('can_force', true)
            ->assertJsonPath('conflicts', [sprintf('%s at Harbour Flat: the price was changed by hand since (now 95.00 EUR).', Wording::day($second['date']))]);

        // Nothing was undone.
        $this->assertSame((int) round($first['to'] * 100), $this->night($first['date'])['rate_override']);

        $undone = $this->undo($batch['id'], force: true)->assertOk()->json('data');

        $this->assertTrue($undone['undo_forced']);
        $this->assertNull($this->night($first['date']));
        $this->assertNull($this->night($second['date']));
    }

    public function test_who_may_undo_and_whose_batches_are_seen(): void
    {
        $this->bookHistory();
        $run = $this->suggest();
        $batch = $this->accept($run, [$this->firstOfKind($run, 'last_minute_discount')['id']])->assertCreated()->json('data');

        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization)->getJson('/api/v1/pricing/assistant/batches')->assertOk()->assertJsonCount(1, 'data');
        $this->undo($batch['id'], user: $reader)->assertForbidden();

        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->undo($batch['id'], user: $agent)->assertForbidden();

        // Another organization sees nothing of it.
        $other = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $stranger = $this->createUser($other, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($stranger, $other)->getJson('/api/v1/pricing/assistant/batches')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAsUser($stranger, $other)->postJson("/api/v1/pricing/assistant/batches/{$batch['id']}/undo", [])->assertNotFound();

        $this->assertSame('applied', DB::table('pricing_assistant_batches')->where('id', $batch['id'])->value('status'));
    }
}
