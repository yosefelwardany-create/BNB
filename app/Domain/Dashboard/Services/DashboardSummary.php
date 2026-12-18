<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Pricing\Models\PropertyPricing;
use App\Domain\Pricing\Services\RevenueAnalytics;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * The dashboard's status cards, in one answer.
 *
 * Each card is a count somebody acts on, built from the same scopes the screen
 * it links to uses, so the number on the card and the list behind the link
 * agree. A card the person may not see is null rather than zero: zero would
 * claim there is nothing, when the truth is that it is not theirs to know.
 *
 * Every figure is a bounded count on an indexed path — one statement per card,
 * never one per property — and a member limited to some properties counts only
 * those. The whole answer is kept for under a minute per person (and per set
 * of permissions, so a change of role shows at once): the dashboard is opened
 * fifty times a day and the figures do not need to be fresher than that.
 *
 * Inbox counts (awaiting reply, unread, needs staff now) are not here: the
 * inbox summary the layout already polls carries them, and two endpoints
 * counting the same threads would sooner or later disagree.
 */
final class DashboardSummary
{
    public const CACHE_SECONDS = 45;

    /** Bookings that are happening: the statuses an arrival or a departure is counted in. */
    private const COMMITTED = [
        ReservationStatus::Confirmed->value,
        ReservationStatus::CheckedIn->value,
        ReservationStatus::CheckedOut->value,
    ];

    public function __construct(
        private readonly AccessControl $access,
        private readonly RevenueAnalytics $revenue,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Organization $organization): array
    {
        $permissions = $this->access->permissionsFor($user, $organization);
        $restricted = $this->access->restrictedPropertyIds($user, $organization);

        $key = sprintf(
            'dashboard:summary:%s:%s:%s',
            $organization->getKey(),
            $user->getKey(),
            sha1(json_encode([$user->isPlatformAdmin(), $permissions, $restricted]) ?: ''),
        );

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($user, $organization, $restricted));
    }

    /**
     * @param  list<string>|null  $restricted
     * @return array<string, mixed>
     */
    private function build(User $user, Organization $organization, ?array $restricted): array
    {
        $zone = in_array($organization->timezone, timezone_identifiers_list(), true) ? $organization->timezone : 'UTC';
        $today = CarbonImmutable::now($zone)->startOfDay();
        $can = fn (string ...$permissions): bool => $this->access->allowsAny($user, $permissions, $organization);

        return [
            // The account's own day, which is what "today" means everywhere
            // on the dashboard, and the dates its links filter on.
            'today' => $today->toDateString(),
            'tomorrow' => $today->addDay()->toDateString(),
            'timezone' => $zone,
            'stays' => $can('reservations.view') ? $this->stays($today, $restricted) : null,
            'held_drafts' => $can('messages.view') ? $this->heldDrafts($restricted) : null,
            'learning' => $can('properties.view') ? $this->learning($user, $organization, $restricted) : null,
            'reviews' => $can('reviews.view', 'reservations.view') ? $this->reviews($restricted) : null,
            'channels' => $can('channels.view', 'channels.manage') ? $this->channels($restricted) : null,
            'occupancy' => $can('revenue.view') ? $this->occupancy($today, $restricted) : null,
            'pricing' => $can('revenue.view') ? $this->pricing($restricted) : null,
        ];
    }

    /**
     * Arrivals and departures today and tomorrow, and who is staying tonight.
     * One statement over the days in question, on the reservations' date
     * indexes.
     *
     * @param  list<string>|null  $restricted
     * @return array<string, int>
     */
    private function stays(CarbonImmutable $today, ?array $restricted): array
    {
        $now = $today->toDateString();
        $next = $today->addDay()->toDateString();
        $staying = [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value];

        $row = Reservation::query()
            ->whereIn('status', self::COMMITTED)
            ->when($restricted !== null, fn (Builder $q) => $q->whereIn('property_id', $restricted ?? []))
            ->where(fn (Builder $q) => $q
                ->whereIn('check_in_date', [$now, $next])
                ->orWhereIn('check_out_date', [$now, $next])
                ->orWhere(fn (Builder $tonight) => $tonight->where('check_in_date', '<=', $now)->where('check_out_date', '>', $now)))
            ->toBase()
            ->selectRaw('count(*) filter (where check_in_date = ?) as arrivals_today', [$now])
            ->selectRaw('count(*) filter (where check_in_date = ?) as arrivals_tomorrow', [$next])
            ->selectRaw('count(*) filter (where check_out_date = ?) as departures_today', [$now])
            ->selectRaw('count(*) filter (where check_out_date = ?) as departures_tomorrow', [$next])
            ->selectRaw(
                'count(*) filter (where check_in_date <= ? and check_out_date > ? and status in (?, ?)) as in_house',
                [$now, $now, ...$staying],
            )
            ->first();

        return [
            'arrivals_today' => (int) ($row->arrivals_today ?? 0),
            'arrivals_tomorrow' => (int) ($row->arrivals_tomorrow ?? 0),
            'departures_today' => (int) ($row->departures_today ?? 0),
            'departures_tomorrow' => (int) ($row->departures_tomorrow ?? 0),
            'in_house' => (int) ($row->in_house ?? 0),
        ];
    }

    /**
     * Threads where the agent held a reply that is still waiting for a
     * person: handed over, not yet answered, and the held draft neither sent
     * nor put away. Read from the handed-over threads only (a short, indexed
     * list), each checked for its note by the messages' conversation index.
     *
     * @param  list<string>|null  $restricted
     * @return array{waiting: int}
     */
    private function heldDrafts(?array $restricted): array
    {
        $waiting = Conversation::query()
            ->when($restricted !== null, fn (Builder $q) => $q->where(fn (Builder $visible) => $visible
                ->whereNull('property_id')
                ->orWhereIn('property_id', $restricted ?? [])))
            ->needsHuman()
            ->whereExists(fn (QueryBuilder $note) => $note
                ->selectRaw('1')
                ->from('messages')
                ->whereColumn('messages.conversation_id', 'conversations.id')
                ->where('messages.is_internal_note', true)
                ->where(fn (QueryBuilder $held) => $held
                    ->whereRaw("(messages.metadata->'held_draft') is not null")
                    ->orWhere('messages.body', 'like', HeldDraft::PREFIX.'%'))
                ->whereRaw("coalesce(messages.metadata->'held_draft'->>'state', ?) = ?", [HeldDraft::PENDING, HeldDraft::PENDING]))
            ->count();

        return ['waiting' => $waiting];
    }

    /**
     * What the agents propose to learn, waiting for somebody to approve or
     * reject it, with the properties that have the most waiting first so the
     * card can link straight to them.
     *
     * @param  list<string>|null  $restricted
     * @return array{waiting: int, may_decide: bool, properties: list<array{id: string, name: string, waiting: int}>}
     */
    private function learning(User $user, Organization $organization, ?array $restricted): array
    {
        $rows = AgentLearningProposal::query()
            ->open()
            ->when($restricted !== null, fn (Builder $q) => $q->whereIn('property_id', $restricted ?? []))
            ->whereHas('property')
            ->toBase()
            ->selectRaw('property_id, count(*) as waiting')
            ->groupBy('property_id')
            ->orderByDesc('waiting')
            ->orderBy('property_id')
            ->get();

        $names = $rows->isEmpty() ? collect() : Property::query()
            ->whereIn('id', $rows->take(3)->pluck('property_id')->all())
            ->pluck('name', 'id');

        return [
            'waiting' => (int) $rows->sum('waiting'),
            'may_decide' => $this->access->allows($user, 'agents.manage', $organization),
            'properties' => $rows->take(3)->map(fn (object $row): array => [
                'id' => (string) $row->property_id,
                'name' => (string) ($names[$row->property_id] ?? 'A property'),
                'waiting' => (int) $row->waiting,
            ])->values()->all(),
        ];
    }

    /**
     * Guest reviews with no reply yet, across the properties the Reviews
     * screen is set to cover, as that screen counts them.
     *
     * @param  list<string>|null  $restricted
     * @return array{awaiting_response: int}
     */
    private function reviews(?array $restricted): array
    {
        $chosen = ReviewPreference::selectedPropertyIds();
        $scope = $restricted === null
            ? $chosen
            : ($chosen === null ? $restricted : array_values(array_intersect($chosen, $restricted)));

        return [
            'awaiting_response' => Review::query()
                ->awaitingResponse()
                ->when($scope !== null, fn (Builder $q) => $q->whereIn('property_id', $scope ?? []))
                ->count(),
        ];
    }

    /**
     * Distribution that is not working: connections in error, mappings that
     * keep failing, and mappings whose changes have not reached the channel
     * yet. The same tests the Channels screen's health line uses.
     *
     * @param  list<string>|null  $restricted
     * @return array{connections: int, accounts_in_error: int, listings_failing: int, listings_behind: int}
     */
    private function channels(?array $restricted): array
    {
        $listings = fn (): Builder => ChannelListing::query()
            ->when($restricted !== null, fn (Builder $q) => $q->whereIn('property_id', $restricted ?? []));

        // A connection is the account's, not a property's: a member limited
        // to some properties is told about their own listings only.
        $accounts = $restricted === null
            ? ChannelAccount::query()->distribution()->toBase()
                ->selectRaw('count(*) as total')
                ->selectRaw('count(*) filter (where status = ?) as in_error', [ChannelAccount::STATUS_ERROR])
                ->first()
            : null;

        return [
            'connections' => (int) ($accounts->total ?? 0),
            'accounts_in_error' => (int) ($accounts->in_error ?? 0),
            'listings_failing' => $listings()->failing()->count(),
            'listings_behind' => $listings()->dirty()->count(),
        ];
    }

    /**
     * Occupancy on the books for the next seven and thirty nights, counted
     * exactly as the Revenue screen counts it.
     *
     * @param  list<string>|null  $restricted
     * @return array<string, array{nights_sold: int, nights_available: int, occupancy_rate: float}>
     */
    private function occupancy(CarbonImmutable $today, ?array $restricted): array
    {
        // An empty list means "everything" to the analytics, so a member
        // limited to no properties at all is answered here, with nothing.
        if ($restricted === []) {
            $none = ['nights_sold' => 0, 'nights_available' => 0, 'occupancy_rate' => 0.0];

            return ['next_7' => $none, 'next_30' => $none];
        }

        $properties = $restricted ?? [];

        return [
            'next_7' => $this->revenue->occupancy($today, $today->addDays(6), $properties),
            'next_30' => $this->revenue->occupancy($today, $today->addDays(29), $properties),
        ];
    }

    /**
     * Properties whose pricing is on Suggest only: the strategies' prices are
     * shown on the Pricing page for a person to take or leave, and nothing
     * changes until somebody does.
     *
     * @param  list<string>|null  $restricted
     * @return array{suggest_only: int, properties: list<array{id: string, name: string}>}
     */
    private function pricing(?array $restricted): array
    {
        $rows = PropertyPricing::query()
            ->where('mode', PropertyPricing::MODE_SUGGEST)
            ->when($restricted !== null, fn (Builder $q) => $q->whereIn('property_id', $restricted ?? []))
            ->whereHas('property')
            ->with('property:id,name')
            ->orderBy('property_id')
            ->get(['id', 'property_id']);

        return [
            'suggest_only' => $rows->count(),
            'properties' => $rows->take(3)->map(fn (PropertyPricing $row): array => [
                'id' => (string) $row->property_id,
                'name' => (string) $row->property?->name,
            ])->values()->all(),
        ];
    }
}
