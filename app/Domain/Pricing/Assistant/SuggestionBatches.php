<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Availability\Models\CalendarDay;
use App\Domain\Availability\Services\CalendarDayEditor;
use App\Domain\Availability\Support\CalendarBounds;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Assistant\Exceptions\SuggestionConflict;
use App\Domain\Pricing\Models\PricingAssistantBatch;
use App\Domain\Pricing\Models\PricingAssistantBatchChange;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Services\PricingSettingsForm;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Accepting the suggestions a person ticked, and undoing them.
 *
 * Every value is written through the same services a person's own edit
 * goes through: nights through {@see CalendarDayEditor} (the calendar's and
 * the Pricing page's manual price and multi-night editing), settings through
 * {@see PricingSettingsForm} and a settings save, with the floor's channel
 * marks from {@see AutomaticPricing::markFloorChange()}. So validation, the
 * floor, the events, automatic pricing and any channel sync a person has
 * switched on behave exactly as for a hand edit; nothing here talks to a
 * channel itself.
 *
 * Before writing anything, every value is checked against what the run
 * showed. If one has moved, nothing is written (409). Each change records
 * the exact value it replaced, "no manual price" included, so Undo can put
 * it back.
 */
final class SuggestionBatches
{
    /** Settings columns a snapshot keeps, so undo can put the row back as it was. */
    private const SETTINGS_FIELDS = ['mode', 'currency', 'minimum_nightly_rate', 'fixed_costs_per_night', 'strategies', 'updated_by_id'];

    public function __construct(
        private readonly CalendarDayEditor $days,
        private readonly AutomaticPricing $pricing,
        private readonly AccessControl $access,
    ) {}

    /**
     * Apply the selected suggestions of a run, and only those.
     *
     * @param  list<string>  $ids
     *
     * @throws ValidationException When the run or a suggestion is not one to apply.
     * @throws AuthorizationException When the person may not change these.
     * @throws SuggestionConflict When a value moved since the run.
     */
    public function apply(PricingAssistantRun $run, array $ids, User $user): PricingAssistantBatch
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));

        if ($ids === []) {
            throw ValidationException::withMessages(['suggestion_ids' => 'Select at least one suggestion to accept.']);
        }

        if ($run->user_id !== null && $run->user_id !== $user->getKey()) {
            throw ValidationException::withMessages(['run_id' => 'These suggestions were made for someone else. Ask the pricing bot for your own.']);
        }

        if ($run->isExpired()) {
            throw ValidationException::withMessages(['run_id' => sprintf(
                'These suggestions are more than %d hours old and prices may have moved. Ask the pricing bot for fresh ones.',
                PricingAssistantRun::LIFETIME_HOURS,
            )]);
        }

        $selected = $run->suggestionsWithIds($ids);
        $missing = array_diff($ids, array_column($selected, 'id'));

        if ($missing !== []) {
            throw ValidationException::withMessages(['suggestion_ids' => sprintf(
                'Not part of these suggestions: %s.',
                implode(', ', $missing),
            )]);
        }

        $properties = $this->properties(array_column($selected, 'property_id'), $user);
        $listings = $this->listings($selected, $properties, $user);
        $this->authorizeSettings($selected, $user);

        return DB::transaction(function () use ($run, $selected, $properties, $listings, $user): PricingAssistantBatch {
            PricingAssistantRun::query()->whereKey($run->getKey())->lockForUpdate()->first();

            $nights = [];
            $settings = [];

            foreach ($selected as $suggestion) {
                foreach ((array) ($suggestion['changes'] ?? []) as $change) {
                    if (($change['type'] ?? null) === PricingAssistantBatchChange::TYPE_SETTING) {
                        $settings[] = ['suggestion' => $suggestion, 'change' => $change];
                    } else {
                        $nights[] = ['suggestion' => $suggestion, 'change' => $change];
                    }
                }
            }

            $conflicts = array_merge(
                $this->nightConflicts($nights, $properties, $listings),
                $this->settingConflicts($settings, $properties),
            );

            if ($conflicts !== []) {
                throw new SuggestionConflict(
                    'Some of these values changed since the suggestions were made, so nothing was applied. Ask the pricing bot for fresh suggestions.',
                    $conflicts,
                );
            }

            $propertyIds = array_values(array_unique(array_column($selected, 'property_id')));
            $count = count($nights) + count($settings);

            $batch = PricingAssistantBatch::query()->create([
                'run_id' => $run->getKey(),
                'created_by_id' => $user->getKey(),
                'status' => PricingAssistantBatch::STATUS_APPLIED,
                'summary' => sprintf(
                    '%d %s on %d %s',
                    $count,
                    $count === 1 ? 'change' : 'changes',
                    count($propertyIds),
                    count($propertyIds) === 1 ? 'property' : 'properties',
                ),
                'suggestions' => array_map(fn (array $suggestion): array => [
                    'id' => $suggestion['id'],
                    'title' => $suggestion['title'],
                    'property_id' => $suggestion['property_id'],
                    'property_name' => $suggestion['property_name'],
                    'kind' => $suggestion['kind'],
                ], $selected),
                'property_ids' => $propertyIds,
                'changes_count' => $count,
            ]);

            $position = 0;
            $position = $this->writeNights($batch, $nights, $listings, $user, $position);
            $this->writeSettings($batch, $settings, $properties, $user, $position);

            return $batch->load(['entries', 'createdBy', 'undoneBy']);
        });
    }

    /**
     * Put back every value a batch changed, exactly as it was.
     *
     * @throws ValidationException When the batch was already undone.
     * @throws AuthorizationException When the person may not change these.
     * @throws SuggestionConflict When a later batch or a person changed the same values.
     */
    public function undo(PricingAssistantBatch $batch, User $user, bool $force = false): PricingAssistantBatch
    {
        $batch->loadMissing('entries');

        if (! $batch->isApplied()) {
            throw ValidationException::withMessages(['batch' => 'This batch was already undone.']);
        }

        $properties = $this->properties((array) $batch->property_ids, $user);
        $listings = $this->listingsForChanges($batch->entries, $user);

        if ($batch->hasSettingChanges() && ! $this->access->allows($user, 'revenue.manage')) {
            throw new AuthorizationException('Undoing a settings change needs permission to manage pricing settings.');
        }

        return DB::transaction(function () use ($batch, $properties, $listings, $user, $force): PricingAssistantBatch {
            $locked = PricingAssistantBatch::query()->whereKey($batch->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->isApplied()) {
                throw ValidationException::withMessages(['batch' => 'This batch was already undone.']);
            }

            $later = $this->laterBatchBlock($batch);

            if ($later !== null) {
                throw new SuggestionConflict($later, [$later]);
            }

            $notes = [];
            $handChanges = [];
            $restore = [];
            $firstOpen = [];

            foreach ($batch->entries as $change) {
                if ($change->type === PricingAssistantBatchChange::TYPE_SETTING) {
                    continue;
                }

                $listing = $listings[$change->listing_id] ?? null;

                if ($listing === null) {
                    $notes[] = sprintf('%s: the listing is gone, so it was left as it is.', Wording::day($change->night->toDateString()));

                    continue;
                }

                $date = $change->night->toDateString();
                $firstOpen[$listing->getKey()] ??= CalendarDayEditor::firstOpenNight($listing, CalendarBounds::for($listing->organization?->timezone));

                if ($date < $firstOpen[$listing->getKey()]) {
                    $notes[] = sprintf('%s at %s is in the past, so it was left as it is.', Wording::day($date), $this->propertyName($properties, $change->property_id));

                    continue;
                }

                $restore[] = $change;
            }

            $current = $this->currentNightValues($restore);

            foreach ($restore as $change) {
                $now = $current[$change->target()] ?? null;
                $applied = $change->applied['value'] ?? null;

                if ($now !== $applied) {
                    $handChanges[] = $this->handChangeLine($change, $now, $properties);
                }

                $previous = $change->previous['value'] ?? null;
                $floor = $change->type === PricingAssistantBatchChange::TYPE_NIGHTLY_PRICE && $previous !== null
                    ? PropertyPricing::forListing($listings[$change->listing_id])?->floorIn((string) $listings[$change->listing_id]->currency)
                    : null;

                if ($floor !== null && (int) $previous < $floor->minorUnits) {
                    $handChanges[] = sprintf(
                        '%s at %s: putting back %s would be below the minimum nightly price of %s set since.',
                        Wording::day($change->night->toDateString()),
                        $this->propertyName($properties, $change->property_id),
                        Wording::money((int) $previous, $floor->currency),
                        Wording::money($floor->minorUnits, $floor->currency),
                    );
                }
            }

            $settingChanges = $batch->entries->where('type', PricingAssistantBatchChange::TYPE_SETTING)->values();

            foreach ($settingChanges as $change) {
                $property = $properties[$change->property_id] ?? null;
                $now = $property === null ? null : $this->settingValue(PropertyPricing::for($property), (string) $change->setting_key);

                if ($property !== null && $now !== ($change->applied['value'] ?? null)) {
                    $handChanges[] = sprintf(
                        '%s at %s was changed by hand since (now %s).',
                        $change->display['label'] ?? $change->setting_key,
                        $property->displayName(),
                        $this->describeSetting((string) $change->setting_key, $now, $property),
                    );
                }
            }

            if ($handChanges !== [] && ! $force) {
                throw new SuggestionConflict(
                    'Some of these values were changed by hand since the batch was accepted, so nothing was undone. Undo anyway to put back the values from before the batch over those changes.',
                    $handChanges,
                    forceable: true,
                );
            }

            $this->restoreSettings($settingChanges, $properties, $user);
            $this->restoreNights($restore, $listings, $user, $force);

            $locked->forceFill([
                'status' => PricingAssistantBatch::STATUS_UNDONE,
                'undone_at' => CarbonImmutable::now(),
                'undone_by_id' => $user->getKey(),
                'undo_forced' => $force && $handChanges !== [],
                'undo_notes' => $notes === [] ? null : $notes,
            ])->save();

            return $locked->load(['entries', 'createdBy', 'undoneBy']);
        });
    }

    /**
     * Why a batch cannot be undone as things stand, or null when it can.
     * Changes a person made by hand are only found by trying (they can be
     * overwritten on purpose); this answers for what always blocks.
     *
     * @param  Collection<int, PricingAssistantBatch>|null  $laterApplied  Applied batches, to save a query per row.
     */
    public function undoBlockedReason(PricingAssistantBatch $batch, ?Collection $laterApplied = null): ?string
    {
        if (! $batch->isApplied()) {
            return 'Already undone.';
        }

        return $this->laterBatchBlock($batch, $laterApplied);
    }

    // -----------------------------------------------------------------
    // Applying
    // -----------------------------------------------------------------

    /**
     * @param  list<array{suggestion: array<string, mixed>, change: array<string, mixed>}>  $nights
     * @param  array<string, Property>  $properties
     * @param  array<string, Listing>  $listings
     * @return list<string>
     */
    private function nightConflicts(array $nights, array $properties, array $listings): array
    {
        if ($nights === []) {
            return [];
        }

        $conflicts = [];
        $byListing = [];

        foreach ($nights as $item) {
            $byListing[$item['change']['apply']['listing_id']][] = $item;
        }

        foreach ($byListing as $listingId => $items) {
            $listing = $listings[$listingId];
            $property = $properties[$listing->property_id];
            $dates = array_map(fn (array $item): string => $item['change']['apply']['date'], $items);
            $from = CarbonImmutable::parse(min($dates));
            $to = CarbonImmutable::parse(max($dates));
            $firstOpen = CalendarDayEditor::firstOpenNight($listing, CalendarBounds::for($listing->organization?->timezone));
            $settings = PropertyPricing::for($property);
            $floor = $settings->floorIn((string) $listing->currency);

            $plan = collect($this->pricing->plan($property, $settings, $listing, $from, (int) $from->diffInDays($to) + 1, withStrategies: false)['nights'])
                ->keyBy('date');

            foreach ($items as $item) {
                $change = $item['change'];
                $apply = $change['apply'];
                $date = $apply['date'];
                $night = $plan->get($date);
                $where = sprintf('%s at %s', Wording::day($date), $property->displayName());

                if ($date < $firstOpen) {
                    $conflicts[] = $where.' is over now.';

                    continue;
                }

                if ($night === null || ! $night->available) {
                    $conflicts[] = $where.' has been booked or closed since.';

                    continue;
                }

                if ($change['type'] === PricingAssistantBatchChange::TYPE_NIGHTLY_PRICE) {
                    if ($night->current->minorUnits !== (int) $apply['from']) {
                        $conflicts[] = sprintf(
                            '%s: the price is now %s, not %s as shown.',
                            $where,
                            Wording::money($night->current->minorUnits, (string) $listing->currency),
                            Wording::money((int) $apply['from'], (string) $listing->currency),
                        );
                    } elseif ($floor !== null && (int) $apply['to'] < $floor->minorUnits) {
                        $conflicts[] = sprintf(
                            '%s: %s is below the minimum nightly price of %s now.',
                            $where,
                            Wording::money((int) $apply['to'], (string) $listing->currency),
                            Wording::money($floor->minorUnits, $floor->currency),
                        );
                    }
                } elseif ($change['type'] === PricingAssistantBatchChange::TYPE_MIN_STAY) {
                    $now = (int) ($night->minimumNights ?? $listing->minimumNights());

                    if ($now !== (int) $apply['from']) {
                        $conflicts[] = sprintf('%s: the minimum stay is now %s, not %s as shown.', $where, Wording::nights($now), Wording::nights((int) $apply['from']));
                    }
                }
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<array{suggestion: array<string, mixed>, change: array<string, mixed>}>  $settings
     * @param  array<string, Property>  $properties
     * @return list<string>
     */
    private function settingConflicts(array $settings, array $properties): array
    {
        $conflicts = [];

        foreach ($settings as $item) {
            $apply = $item['change']['apply'];
            $property = $properties[$apply['property_id']];
            $now = $this->settingValue(PropertyPricing::for($property), (string) $apply['key']);

            if ($now !== $apply['from']) {
                $conflicts[] = sprintf(
                    '%s at %s is now %s, not %s as shown.',
                    $item['change']['label'] ?? $apply['key'],
                    $property->displayName(),
                    $this->describeSetting((string) $apply['key'], $now, $property),
                    $this->describeSetting((string) $apply['key'], $apply['from'], $property),
                );
            }
        }

        return $conflicts;
    }

    /**
     * Write the nights, consecutive nights with the same new value in one
     * call, prices first, and record what each replaced.
     *
     * @param  list<array{suggestion: array<string, mixed>, change: array<string, mixed>}>  $nights
     * @param  array<string, Listing>  $listings
     */
    private function writeNights(PricingAssistantBatch $batch, array $nights, array $listings, User $user, int $position): int
    {
        if ($nights === []) {
            return $position;
        }

        $current = $this->rawCalendar($nights, $listings);
        $groups = [];

        foreach ($nights as $item) {
            $change = $item['change'];
            $column = $change['type'] === PricingAssistantBatchChange::TYPE_NIGHTLY_PRICE ? 'rate_override' : 'minimum_nights';
            $apply = $change['apply'];
            $key = $apply['listing_id'].'|'.$column;
            $previous = $current[$apply['listing_id']][$apply['date']][$column] ?? null;

            PricingAssistantBatchChange::query()->create([
                'batch_id' => $batch->getKey(),
                'suggestion_id' => $item['suggestion']['id'],
                'property_id' => $item['suggestion']['property_id'],
                'listing_id' => $apply['listing_id'],
                'type' => $change['type'],
                'night' => $apply['date'],
                'previous' => ['value' => $previous],
                'applied' => ['value' => (int) $apply['to']],
                'display' => [
                    'from' => $change['from'] ?? null,
                    'to' => $change['to'] ?? null,
                    'currency' => $item['suggestion']['currency'] ?? null,
                    'property_name' => $item['suggestion']['property_name'] ?? null,
                ],
                'position' => $position++,
            ]);

            $groups[$key][$apply['date']] = (int) $apply['to'];
        }

        uksort($groups, fn (string $a, string $b): int => (str_ends_with($b, 'rate_override') <=> str_ends_with($a, 'rate_override')) ?: strcmp($a, $b));

        foreach ($groups as $key => $values) {
            [$listingId, $column] = explode('|', $key);
            $this->writeRuns($listings[$listingId], $column, $values, $user, enforceFloor: true);
        }

        return $position;
    }

    /**
     * @param  list<array{suggestion: array<string, mixed>, change: array<string, mixed>}>  $settings
     * @param  array<string, Property>  $properties
     */
    private function writeSettings(PricingAssistantBatch $batch, array $settings, array $properties, User $user, int $position): void
    {
        $byProperty = [];

        foreach ($settings as $item) {
            $byProperty[$item['change']['apply']['property_id']][] = $item;
        }

        foreach ($byProperty as $propertyId => $items) {
            $property = $properties[$propertyId];
            $row = PropertyPricing::for($property);
            $before = $this->snapshot($row);
            $previous = [];
            $data = [];

            foreach ($items as $item) {
                $key = (string) $item['change']['apply']['key'];
                $previous[$key] = $this->settingValue($row, $key);
                $data = array_replace_recursive($data, $this->settingData($key, $item['change']['apply']['to']));
            }

            $data = Validator::make($data, PricingSettingsForm::rules())->validate();
            $was = $row->replicate();

            PricingSettingsForm::fill($row, $data, $property);
            $row->updated_by_id = $user->getKey();
            $row->save();

            if ($was->floor() !== $row->floor() || $was->currency !== $row->currency) {
                $this->pricing->markFloorChange($property, $was, $row);
            }

            $after = $this->snapshot($row->refresh());

            foreach ($items as $item) {
                $key = (string) $item['change']['apply']['key'];

                PricingAssistantBatchChange::query()->create([
                    'batch_id' => $batch->getKey(),
                    'suggestion_id' => $item['suggestion']['id'],
                    'property_id' => $propertyId,
                    'listing_id' => null,
                    'type' => PricingAssistantBatchChange::TYPE_SETTING,
                    'night' => null,
                    'setting_key' => $key,
                    'previous' => ['value' => $previous[$key], 'settings' => $before],
                    'applied' => ['value' => $this->settingValue($row, $key), 'settings' => $after],
                    'display' => [
                        'label' => $item['change']['label'] ?? $key,
                        'from' => $item['change']['from'] ?? null,
                        'to' => $item['change']['to'] ?? null,
                        'property_name' => $property->displayName(),
                    ],
                    'position' => $position++,
                ]);
            }
        }
    }

    // -----------------------------------------------------------------
    // Undoing
    // -----------------------------------------------------------------

    /**
     * @param  list<PricingAssistantBatchChange>  $changes
     * @param  array<string, Listing>  $listings
     */
    private function restoreNights(array $changes, array $listings, User $user, bool $force): void
    {
        $groups = [];

        foreach ($changes as $change) {
            $groups[$change->listing_id.'|'.$change->column()][$change->night->toDateString()] = $change->previous['value'] ?? null;
        }

        foreach ($groups as $key => $values) {
            [$listingId, $column] = explode('|', $key);
            $this->writeRuns($listings[$listingId], $column, $values, $user, enforceFloor: ! $force);
        }
    }

    /**
     * @param  Collection<int, PricingAssistantBatchChange>  $changes
     * @param  array<string, Property>  $properties
     */
    private function restoreSettings(Collection $changes, array $properties, User $user): void
    {
        foreach ($changes->groupBy('property_id') as $propertyId => $items) {
            $property = $properties[$propertyId] ?? null;

            if ($property === null) {
                continue;
            }

            $row = PropertyPricing::for($property);
            $was = $row->replicate();
            $after = $items->first()->applied['settings'] ?? null;
            $before = $items->first()->previous['settings'] ?? null;

            if ($after !== null && $before !== null && $this->canonical($this->snapshot($row)) === $this->canonical($after)) {
                // Nothing else changed since: the row goes back exactly.
                if (! ($before['exists'] ?? false)) {
                    if ($row->exists) {
                        $row->delete();
                    }

                    $row = PropertyPricing::for($property);
                } else {
                    foreach (self::SETTINGS_FIELDS as $field) {
                        $row->setAttribute($field, $before[$field] ?? null);
                    }

                    $row->save();
                }
            } else {
                // Other settings were changed by hand since: only the values
                // this batch set go back, and those other changes stay.
                $data = [];

                foreach ($items as $change) {
                    $data = array_replace_recursive($data, $this->settingData((string) $change->setting_key, $change->previous['value'] ?? null));
                }

                $data = Validator::make($data, PricingSettingsForm::rules())->validate();
                PricingSettingsForm::fill($row, $data, $property);
                $row->updated_by_id = $user->getKey();
                $row->save();
            }

            if ($was->floor() !== $row->floor() || $was->currency !== $row->currency) {
                $this->pricing->markFloorChange($property, $was, $row);
            }
        }
    }

    /**
     * The message when a later batch, still applied, changed any of the
     * same nights or settings; null when none did.
     *
     * @param  Collection<int, PricingAssistantBatch>|null  $applied
     */
    private function laterBatchBlock(PricingAssistantBatch $batch, ?Collection $applied = null): ?string
    {
        $applied ??= PricingAssistantBatch::query()
            ->where('status', PricingAssistantBatch::STATUS_APPLIED)
            ->where('id', '>', $batch->getKey())
            ->with('entries')
            ->get();

        $later = $applied->filter(fn (PricingAssistantBatch $other): bool => $other->getKey() > $batch->getKey() && $other->isApplied());

        if ($later->isEmpty()) {
            return null;
        }

        $targets = $batch->entries->map(fn (PricingAssistantBatchChange $change): string => $change->target())->flip();

        foreach ($later->sortBy('id') as $other) {
            foreach ($other->entries as $change) {
                if ($targets->has($change->target())) {
                    return sprintf(
                        'A later accepted batch (%s) changed some of the same nights or settings. Undo that one first.',
                        $other->created_at?->format('j M, H:i') ?? 'newer',
                    );
                }
            }
        }

        return null;
    }

    private function handChangeLine(PricingAssistantBatchChange $change, mixed $now, array $properties): string
    {
        $where = sprintf('%s at %s', Wording::day($change->night->toDateString()), $this->propertyName($properties, $change->property_id));

        if ($change->type === PricingAssistantBatchChange::TYPE_NIGHTLY_PRICE) {
            $currency = (string) ($change->display['currency'] ?? $properties[$change->property_id]?->currency ?? 'EUR');

            return sprintf(
                '%s: the price was changed by hand since (now %s).',
                $where,
                $now === null ? 'no manual price' : Wording::money((int) $now, $currency),
            );
        }

        return sprintf(
            '%s: the minimum stay was changed by hand since (now %s).',
            $where,
            $now === null ? 'the listing\'s usual minimum' : Wording::nights((int) $now),
        );
    }

    // -----------------------------------------------------------------
    // Reading values
    // -----------------------------------------------------------------

    /**
     * The raw calendar values of the nights a batch writes, before it
     * writes them.
     *
     * @param  list<array{suggestion: array<string, mixed>, change: array<string, mixed>}>  $nights
     * @param  array<string, Listing>  $listings
     * @return array<string, array<string, array{rate_override: int|null, minimum_nights: int|null}>>
     */
    private function rawCalendar(array $nights, array $listings): array
    {
        $dates = [];

        foreach ($nights as $item) {
            $dates[$item['change']['apply']['listing_id']][] = $item['change']['apply']['date'];
        }

        $values = [];

        foreach ($dates as $listingId => $list) {
            CalendarDay::query()
                ->where('listing_id', $listingId)
                ->whereIn('calendar_date', array_values(array_unique($list)))
                ->get(['calendar_date', 'rate_override', 'minimum_nights'])
                ->each(function (CalendarDay $day) use (&$values, $listingId): void {
                    $values[$listingId][$day->calendar_date->toDateString()] = [
                        'rate_override' => $day->rate_override === null ? null : (int) $day->rate_override,
                        'minimum_nights' => $day->minimum_nights === null ? null : (int) $day->minimum_nights,
                    ];
                });
        }

        return $values;
    }

    /**
     * The raw value now of each night a batch changed, by target.
     *
     * @param  list<PricingAssistantBatchChange>  $changes
     * @return array<string, int|null>
     */
    private function currentNightValues(array $changes): array
    {
        $values = [];
        $dates = [];

        foreach ($changes as $change) {
            $dates[$change->listing_id][] = $change->night->toDateString();
        }

        $rows = [];

        foreach ($dates as $listingId => $list) {
            CalendarDay::query()
                ->where('listing_id', $listingId)
                ->whereIn('calendar_date', array_values(array_unique($list)))
                ->get(['calendar_date', 'rate_override', 'minimum_nights'])
                ->each(function (CalendarDay $day) use (&$rows, $listingId): void {
                    $rows[$listingId][$day->calendar_date->toDateString()] = $day;
                });
        }

        foreach ($changes as $change) {
            $row = $rows[$change->listing_id][$change->night->toDateString()] ?? null;
            $raw = $row?->getAttribute((string) $change->column());
            $values[$change->target()] = $raw === null ? null : (int) $raw;
        }

        return $values;
    }

    private function settingValue(PropertyPricing $settings, string $key): mixed
    {
        if ($key === 'minimum_nightly_rate' || $key === 'fixed_costs_per_night') {
            $value = $settings->getAttribute($key);

            return $value === null || (int) $value === 0 ? null : (int) $value;
        }

        if (preg_match('/^strategies\.([a-z_]+)\.([a-z_]+)$/', $key, $match) === 1) {
            return $settings->strategyConfig()[$match[1]][$match[2]] ?? null;
        }

        return $settings->getAttribute($key);
    }

    /**
     * A key and value as the settings save takes them.
     *
     * @return array<string, mixed>
     */
    private function settingData(string $key, mixed $value): array
    {
        if (preg_match('/^strategies\.([a-z_]+)\.([a-z_]+)$/', $key, $match) === 1) {
            return ['strategies' => [$match[1] => [$match[2] => $value]]];
        }

        if ($key === 'minimum_nightly_rate' || $key === 'fixed_costs_per_night') {
            return [$key => $value];
        }

        throw ValidationException::withMessages(['suggestion_ids' => sprintf('The bot cannot change the setting %s.', $key)]);
    }

    private function describeSetting(string $key, mixed $value, Property $property): string
    {
        if ($key === 'minimum_nightly_rate' || $key === 'fixed_costs_per_night') {
            return $value === null ? 'not set' : Wording::money((int) $value, (string) $property->currency);
        }

        if (is_bool($value)) {
            return $value ? 'on' : 'off';
        }

        return $value === null ? 'not set' : (string) json_encode($value);
    }

    /**
     * The settings row as it is, for putting it back.
     *
     * @return array<string, mixed>
     */
    private function snapshot(PropertyPricing $settings): array
    {
        $snapshot = ['exists' => $settings->exists];

        foreach (self::SETTINGS_FIELDS as $field) {
            $snapshot[$field] = $settings->exists ? $settings->getAttribute($field) : null;
        }

        return $snapshot;
    }

    /** A value as text with object keys sorted, to compare JSON read back from the database. */
    private function canonical(mixed $value): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return (string) json_encode($sort($value));
    }

    // -----------------------------------------------------------------
    // Who may change what
    // -----------------------------------------------------------------

    /**
     * The properties, checked to be the organization's and the person's.
     *
     * @param  list<string>  $ids
     * @return array<string, Property>
     */
    private function properties(array $ids, User $user): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $restricted = $this->access->restrictedPropertyIds($user);

        if ($restricted !== null && array_diff($ids, $restricted) !== []) {
            throw new AuthorizationException('Some of these changes are for properties that are not yours.');
        }

        return Property::query()->whereKey($ids)->get()->keyBy(fn (Property $property): string => (string) $property->getKey())->all();
    }

    /**
     * The listings the suggestions write, each one the person may edit.
     *
     * @param  list<array<string, mixed>>  $suggestions
     * @param  array<string, Property>  $properties
     * @return array<string, Listing>
     */
    private function listings(array $suggestions, array $properties, User $user): array
    {
        $ids = [];

        foreach ($suggestions as $suggestion) {
            if (! isset($properties[$suggestion['property_id']])) {
                throw ValidationException::withMessages(['suggestion_ids' => 'A property in these suggestions no longer exists.']);
            }

            foreach ((array) ($suggestion['changes'] ?? []) as $change) {
                if (isset($change['apply']['listing_id'])) {
                    $ids[$change['apply']['listing_id']] = $suggestion['property_id'];
                }
            }
        }

        $listings = Listing::query()->whereKey(array_keys($ids))->with(['property', 'organization'])->get()->keyBy(fn (Listing $listing): string => (string) $listing->getKey());

        foreach ($ids as $id => $propertyId) {
            $listing = $listings->get($id);

            if ($listing === null || $listing->property_id !== $propertyId) {
                throw ValidationException::withMessages(['suggestion_ids' => 'A listing in these suggestions no longer exists.']);
            }

            if (! Gate::forUser($user)->allows('update', $listing)) {
                throw new AuthorizationException('Changing these prices needs permission to edit the listing\'s calendar.');
            }
        }

        return $listings->all();
    }

    /**
     * @param  Collection<int, PricingAssistantBatchChange>  $changes
     * @return array<string, Listing>
     */
    private function listingsForChanges(Collection $changes, User $user): array
    {
        $ids = $changes->pluck('listing_id')->filter()->unique()->values()->all();
        $listings = Listing::query()->whereKey($ids)->with(['property', 'organization'])->get()->keyBy(fn (Listing $listing): string => (string) $listing->getKey());

        foreach ($listings as $listing) {
            if (! Gate::forUser($user)->allows('update', $listing)) {
                throw new AuthorizationException('Undoing these prices needs permission to edit the listing\'s calendar.');
            }
        }

        return $listings->all();
    }

    /**
     * @param  list<array<string, mixed>>  $suggestions
     */
    private function authorizeSettings(array $suggestions, User $user): void
    {
        foreach ($suggestions as $suggestion) {
            foreach ((array) ($suggestion['changes'] ?? []) as $change) {
                if (($change['type'] ?? null) === PricingAssistantBatchChange::TYPE_SETTING && ! $this->access->allows($user, 'revenue.manage')) {
                    throw new AuthorizationException('Changing pricing settings needs permission to manage them. Untick the settings suggestions, or ask a manager.');
                }
            }
        }
    }

    /**
     * Write values night by night as runs: consecutive nights with the same
     * value go in one call to the calendar editor.
     *
     * @param  array<string, int|null>  $values  date => value
     */
    private function writeRuns(Listing $listing, string $column, array $values, User $user, bool $enforceFloor): void
    {
        ksort($values);
        $run = null;

        foreach ($values as $date => $value) {
            if ($run !== null && $run['value'] === $value && CarbonImmutable::parse($run['to'])->addDay()->toDateString() === $date) {
                $run['to'] = $date;

                continue;
            }

            if ($run !== null) {
                $this->days->write($listing, CarbonImmutable::parse($run['from']), CarbonImmutable::parse($run['to']), [$column => $run['value']], null, (string) $user->getKey(), $enforceFloor);
            }

            $run = ['from' => $date, 'to' => $date, 'value' => $value];
        }

        if ($run !== null) {
            $this->days->write($listing, CarbonImmutable::parse($run['from']), CarbonImmutable::parse($run['to']), [$column => $run['value']], null, (string) $user->getKey(), $enforceFloor);
        }
    }

    /**
     * @param  array<string, Property>  $properties
     */
    private function propertyName(array $properties, ?string $id): string
    {
        return isset($properties[$id]) ? $properties[$id]->displayName() : 'a property';
    }
}
