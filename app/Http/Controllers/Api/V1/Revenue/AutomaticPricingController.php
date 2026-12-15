<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Revenue;

use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Pricing\Models\AutomaticPricingChange;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\AutomaticPricing;
use App\Domain\Pricing\Services\DraftPricingPreview;
use App\Domain\Pricing\Strategies\StrategyCatalogue;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Manage > Pricing.
 *
 * Reading needs `revenue.view`; changing anything needs `revenue.manage`
 * (both checked on the route). A person restricted to some properties sees
 * and changes only those.
 *
 * What each write does, because they are not all alike:
 *
 *  - Saving settings never turns Automatic on. Automatic is reached only
 *    through {@see activate()}, which needs the confirmation of a preview the
 *    person has seen and records who turned it on and when.
 *  - Leaving Automatic (to Off or Suggest only) puts every night back to its
 *    price without automation, logs each one that moves and sends it.
 *  - Saving a different minimum nightly price changes prices in every mode,
 *    because the floor is a person's hard rule rather than a strategy: the
 *    nights it moves are sent to the channels at once.
 *  - Changing strategies while Automatic is on takes effect at the next
 *    recompute (the property's midnight, or the next booking), or straight
 *    away through the preview and "apply now".
 *  - The live preview ({@see draftPreview()}) writes nothing at all: the
 *    typed settings go on a copy that is never saved.
 */
class AutomaticPricingController extends Controller
{
    public function __construct(
        private readonly AutomaticPricing $pricing,
        private readonly AccessControl $access,
        private readonly ChannelAdapterRegistry $adapters,
        private readonly DraftPricingPreview $drafts,
    ) {}

    /**
     * Every property the person may see, with its mode and floor.
     */
    public function index(): JsonResponse
    {
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        $properties = Property::query()
            ->when($restricted !== null, fn ($q) => $q->whereIn('id', $restricted))
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->limit(500)
            ->get();

        $settings = PropertyPricing::query()
            ->whereIn('property_id', $properties->modelKeys())
            ->get()
            ->keyBy('property_id');

        return response()->json(['data' => $properties->map(function (Property $property) use ($settings): array {
            $row = $settings->get($property->getKey());
            $floor = $row?->floor();

            return [
                'id' => $property->getKey(),
                'name' => $property->displayName(),
                'currency' => $property->currency,
                'timezone' => $property->timezone,
                'mode' => $row->mode ?? PropertyPricing::MODE_OFF,
                'floor' => $floor === null ? null : Money::of($floor, (string) $row->currency)->jsonSerialize(),
            ];
        })->values()]);
    }

    public function show(Request $request, Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        $data = $request->validate([
            'listing_id' => ['sometimes', 'nullable', 'string'],
            // The first night of the table, for a page moved past the next
            // 30. Up to a year ahead, the calendar's own reach.
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $from = null;

        if (($data['from'] ?? null) !== null) {
            $from = CarbonImmutable::parse($data['from']);
            $latest = $this->latestTableStart($property);

            if ($from->greaterThan($latest)) {
                throw ValidationException::withMessages(['from' => sprintf(
                    'Prices can be shown up to a year ahead: start on %s or earlier.',
                    $latest->toDateString(),
                )]);
            }
        }

        return response()->json(['data' => $this->payload($property, $data['listing_id'] ?? null, $from)]);
    }

    /** The last first night the table may start on: 30 nights ending a year from the property's today. */
    private function latestTableStart(Property $property): CarbonImmutable
    {
        return $this->pricing->localToday($property)->addYear()->subDays(AutomaticPricing::TABLE_NIGHTS);
    }

    public function update(Request $request, Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(PropertyPricing::MODES)],
            'listing_id' => ['sometimes', 'nullable', 'string'],
        ] + self::settingsRules());

        $settings = PropertyPricing::for($property);
        $user = $this->currentUser();
        $mode = $data['mode'] ?? $settings->mode;

        if ($mode === PropertyPricing::MODE_AUTOMATIC && ! $settings->isAutomatic()) {
            throw ValidationException::withMessages([
                'mode' => 'Automatic is turned on from its preview, which shows how many nights will change and by how much first.',
            ]);
        }

        // Leaving Automatic first, so the prices it logs as restored are the
        // ones that were really being charged.
        if ($settings->exists && $settings->isAutomatic() && $mode !== PropertyPricing::MODE_AUTOMATIC) {
            $this->pricing->deactivate($property, $settings, $mode, $user);
        }

        $before = $settings->replicate();

        DB::transaction(function () use ($settings, $data, $property, $mode, $user): void {
            $this->fill($settings, $data, $property);
            $settings->mode = $mode;
            $settings->updated_by_id = $user->getKey();
            $settings->save();
        });

        if ($before->floor() !== $settings->floor() || $before->currency !== $settings->currency) {
            $this->pricing->markFloorChange($property, $before, $settings);
        }

        return response()->json(['data' => $this->payload($property, $data['listing_id'] ?? null)]);
    }

    /**
     * What Automatic would change now. Writes nothing.
     */
    public function preview(Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        return response()->json(['data' => $this->pricing->preview($property, PropertyPricing::for($property))]);
    }

    /**
     * The live preview: the next 30 nights as settings nobody has saved yet
     * would price them, and for each strategy a worked example and the next
     * 14 nights with that strategy alone (the cards' calendar strips, in this
     * one request rather than one per card). Reads only: the typed settings
     * go on a copy of the saved ones that is never saved, and nothing is
     * stored, logged or marked for a channel.
     *
     * A GET, with the settings as one JSON parameter, because it changes
     * nothing. They are checked with the save's own rules, so a preview only
     * ever shows settings that would save.
     */
    public function draftPreview(Request $request, Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        $query = $request->validate([
            'settings' => ['sometimes', 'nullable', 'json', 'max:50000'],
            'listing_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $given = json_decode((string) ($query['settings'] ?? '{}'), true);
        $data = Validator::make(is_array($given) ? $given : [], self::settingsRules())->validate();

        $draft = PropertyPricing::for($property)->replicate();
        $this->fill($draft, $data, $property);

        $listings = $this->pricing->listings($property);
        $listing = $listings->firstWhere('id', $query['listing_id'] ?? null) ?? $listings->first();

        return response()->json(['data' => $listing instanceof Listing
            ? $this->drafts->preview($property, $draft, $listing)
            : ['nights' => [], 'notes' => [], 'floor' => null, 'examples' => [], 'strategies' => []]]);
    }

    /**
     * Turn Automatic on (or apply now while it is on), confirming the numbers
     * the preview showed.
     */
    public function activate(Request $request, Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'nights' => ['required', 'integer', 'min:0'],
            'total_change' => ['required', 'integer'],
            'listing_id' => ['sometimes', 'nullable', 'string'],
        ], [
            'confirm.accepted' => 'Confirm the preview to turn Automatic on.',
            'confirm.required' => 'Confirm the preview to turn Automatic on.',
        ]);

        $run = $this->pricing->activate($property, $this->currentUser(), (int) $data['nights'], (int) $data['total_change']);

        return response()->json([
            'data' => $this->payload($property, $data['listing_id'] ?? null),
            'run' => [
                'nights' => $run['nights'],
                'total_change' => Money::of($run['total_change'], $property->currency)->jsonSerialize(),
                'run_id' => $run['run_id'],
            ],
        ]);
    }

    /**
     * The log of what automatic pricing changed, newest first.
     */
    public function changes(Property $property): JsonResponse
    {
        $this->authorizeProperty($property);

        $page = AutomaticPricingChange::query()
            ->with(['listing', 'user', 'revertedBy'])
            ->where('property_id', $property->getKey())
            ->orderByDesc('id')
            ->paginate($this->perPage(25, 100));

        $automatic = PropertyPricing::for($property)->isAutomatic();
        $today = $this->pricing->localToday($property)->toDateString();

        // The newest change on each night on this page: only that one can be
        // put back.
        $latest = AutomaticPricingChange::query()
            ->where('property_id', $property->getKey())
            ->whereIn('night', collect($page->items())->map(fn (AutomaticPricingChange $c): string => $c->night->toDateString())->unique()->values())
            ->selectRaw('listing_id, night, max(id) as latest_id')
            ->groupBy('listing_id', 'night')
            ->pluck('latest_id')
            ->all();

        $rows = collect($page->items())->map(function (AutomaticPricingChange $change) use ($automatic, $today, $latest): array {
            $refusal = match (true) {
                $change->kind !== AutomaticPricingChange::KIND_AUTOMATIC => 'Not an automatic change.',
                $change->reverted_at !== null => 'Reverted.',
                $change->night->toDateString() < $today => 'That night has passed.',
                ! $automatic => 'Automatic pricing is off for this property.',
                ! in_array($change->getKey(), $latest, true) => 'A later change on this night replaced it.',
                default => null,
            };

            return [
                'id' => $change->getKey(),
                'listing' => ['id' => $change->listing_id, 'name' => $change->listing?->name],
                'night' => $change->night->toDateString(),
                'kind' => $change->kind,
                'trigger' => $change->trigger,
                'old' => Money::of($change->old_rate, $change->currency)->jsonSerialize(),
                'new' => Money::of($change->new_rate, $change->currency)->jsonSerialize(),
                'change' => Money::of($change->new_rate - $change->old_rate, $change->currency)->jsonSerialize(),
                'reason' => $change->reason,
                'run_id' => $change->run_id,
                'by' => $change->user === null ? null : ['id' => $change->user->getKey(), 'name' => $change->user->name],
                'created_at' => $change->created_at?->toIso8601String(),
                'reverted_at' => $change->reverted_at?->toIso8601String(),
                'reverted_by' => $change->revertedBy === null ? null : ['id' => $change->revertedBy->getKey(), 'name' => $change->revertedBy->name],
                'revertible' => $refusal === null,
                'not_revertible_because' => $refusal,
            ];
        });

        return response()->json([
            'data' => $rows->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * One click: put an automatic change back, and keep it that way.
     */
    public function revert(AutomaticPricingChange $change): JsonResponse
    {
        $change->loadMissing('listing.property');
        $property = $change->listing?->property;

        abort_if($property === null, 404);
        $this->authorizeProperty($property);

        $revert = $this->pricing->revert($change, $this->currentUser());

        return response()->json([
            'data' => [
                'id' => $revert->getKey(),
                'night' => $revert->night->toDateString(),
                'old' => Money::of($revert->old_rate, $revert->currency)->jsonSerialize(),
                'new' => Money::of($revert->new_rate, $revert->currency)->jsonSerialize(),
                'reverts_change_id' => $revert->reverts_change_id,
            ],
        ]);
    }

    /**
     * Everything the page shows for one property.
     *
     * @return array<string, mixed>
     */
    private function payload(Property $property, ?string $listingId, ?CarbonImmutable $from = null): array
    {
        $settings = PropertyPricing::for($property);
        $settings->loadMissing('activatedBy');
        $listings = $this->pricing->listings($property);

        $listing = $listings->firstWhere('id', $listingId) ?? $listings->first();
        $table = $listing instanceof Listing
            ? $this->pricing->table($property, $settings, $listing, $from)
            : ['nights' => [], 'notes' => [], 'from' => $this->pricing->localToday($property)->toDateString()];

        $money = fn (?int $amount): ?array => $amount === null ? null : Money::of($amount, $settings->currency ?? $property->currency)->jsonSerialize();

        return [
            'property' => [
                'id' => $property->getKey(),
                'name' => $property->displayName(),
                'currency' => $property->currency,
                'timezone' => $property->timezone,
            ],
            'settings' => [
                'mode' => $settings->mode,
                'minimum_nightly_rate' => $money($settings->minimum_nightly_rate),
                'fixed_costs_per_night' => $money($settings->fixed_costs_per_night),
                'floor' => $money($settings->floor()),
                'strategies' => $settings->strategyConfig(),
                'activated_at' => $settings->activated_at?->toIso8601String(),
                'activated_by' => $settings->activatedBy === null ? null : [
                    'id' => $settings->activatedBy->getKey(),
                    'name' => $settings->activatedBy->name,
                ],
                'last_run_at' => $settings->last_run_at?->toIso8601String(),
            ],
            'strategies' => StrategyCatalogue::describe(),
            'horizon_days' => StrategyCatalogue::HORIZON_DAYS,
            'listings' => $listings->map(fn (Listing $l): array => [
                'id' => $l->getKey(),
                'name' => $l->name,
                'is_primary' => (bool) $l->is_primary,
            ])->values(),
            'listing_id' => $listing?->getKey(),
            'nights' => $table['nights'],
            // Where the table starts, and the latest it may: the page moves
            // through the year 30 nights at a time.
            'nights_from' => $table['from'],
            'nights_latest_from' => $this->latestTableStart($property)->toDateString(),
            'notes' => $table['notes'],
            'channels' => $this->channels($property),
            'can_manage' => $this->access->allows($this->currentUser(), 'revenue.manage'),
        ];
    }

    /**
     * Where this property's prices go, and whether each connection takes
     * them, so the page can say plainly when Automatic changes prices in
     * Habitat only.
     *
     * @return list<array{name: string, channel: string, receives_rates: bool}>
     */
    private function channels(Property $property): array
    {
        return ChannelListing::query()
            ->with('account')
            ->active()
            ->where('property_id', $property->getKey())
            ->get()
            ->filter(fn (ChannelListing $mapping): bool => $mapping->account !== null)
            ->map(function (ChannelListing $mapping): array {
                try {
                    $prices = $this->adapters->make($mapping->account->channel)->supports(ChannelAdapterInterface::CAPABILITY_PRICING);
                } catch (Throwable) {
                    $prices = false;
                }

                return [
                    'name' => (string) ($mapping->account->name ?: $mapping->account->channel),
                    'channel' => (string) $mapping->account->channel,
                    'receives_rates' => $prices && $mapping->account->isConnected() && (bool) $mapping->account->sync_rates,
                ];
            })
            ->unique(fn (array $row): string => $row['name'].'|'.$row['channel'])
            ->values()
            ->all();
    }

    /**
     * What a person may type on the page: the floor's two amounts and the
     * strategies. The save and the live preview check the same rules.
     *
     * @return array<string, mixed>
     */
    private static function settingsRules(): array
    {
        return [
            'minimum_nightly_rate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'fixed_costs_per_night' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ] + StrategyCatalogue::rules();
    }

    /**
     * Put typed settings on a settings row: the floor's two amounts, and the
     * strategies merged over what is there. Saves nothing; the save and the
     * live preview both use it, so the preview prices exactly what saving
     * would store.
     *
     * @param  array<string, mixed>  $data
     */
    private function fill(PropertyPricing $settings, array $data, Property $property): void
    {
        if (array_key_exists('minimum_nightly_rate', $data)) {
            $settings->minimum_nightly_rate = $data['minimum_nightly_rate'] ?: null;
        }

        if (array_key_exists('fixed_costs_per_night', $data)) {
            $settings->fixed_costs_per_night = $data['fixed_costs_per_night'] ?: null;
        }

        if (array_key_exists('strategies', $data)) {
            $current = $settings->strategyConfig();

            foreach ((array) $data['strategies'] as $key => $given) {
                if (isset($current[$key]) && is_array($given)) {
                    $current[$key] = array_merge($current[$key], $given);
                }
            }

            $settings->strategies = StrategyCatalogue::normalise($current);
        }

        // The amounts are typed in the property's currency.
        $settings->currency = $property->currency;
    }

    private function authorizeProperty(Property $property): void
    {
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        abort_if($restricted !== null && ! in_array($property->getKey(), $restricted, true), 403, 'This property is not one of yours.');
    }
}
