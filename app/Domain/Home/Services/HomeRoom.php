<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Services\AgentRoster;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Support\Words;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The room: every agent in the state its records support, what needs the
 * person, and one sentence about today.
 *
 * Each part is read on its own. One that cannot be read is named as such and
 * the rest of the room still opens: "not known" is an answer here, and a guess
 * is not.
 */
class HomeRoom
{
    /** A connection that has not brought anything in for this long is old. */
    public const STALE_HOURS = 3;

    public function __construct(
        private readonly HomeAttention $attention,
        private readonly HomeActivity $activity,
        private readonly HomeBrief $brief,
        private readonly HomeLines $lines,
        private readonly AIProviderRegistry $providers,
        private readonly AccessControl $access,
    ) {}

    /** @return array<string, mixed> */
    public function for(HomeContext $context, ?HomeDay $lastVisit): array
    {
        $stale = [];
        $read = function (string $label, callable $part, mixed $otherwise) use (&$stale): mixed {
            try {
                return $part();
            } catch (Throwable $e) {
                report($e);
                $stale[] = ['label' => $label, 'message' => 'This could not be read just now, so it is not shown.'];

                return $otherwise;
            }
        };

        $context->properties->loadMissing('coverPhoto');

        /** @var Collection<int, Attention>|null $attention */
        $attention = $read('What needs you', fn () => $this->attention->for($context), null);
        $activity = $read('What the agents are doing', fn () => $this->activity->for($context), null);
        $offline = $read('Connections', fn () => $this->offline($context), null);
        $known = $attention ?? collect();
        $lines = $attention === null || $activity === null ? [] : $read(
            'What the agents say',
            fn () => $this->lines->for($context, $known, $activity, $offline ?? [], $lastVisit),
            [],
        );

        return [
            'workspace' => [
                'id' => $context->organization->getKey(),
                'name' => $context->organization->name,
                'timezone' => $context->zone(),
                'timezone_label' => CarbonImmutable::now($context->zone())->format('T'),
            ],
            'today' => $context->today->toDateString(),
            'brief' => $read('Today’s sentence', fn () => $attention === null
                ? ['sentence' => 'What needs you could not be read just now.', 'tone' => 'busy', 'detail' => null, 'glance' => null, 'slip' => null]
                : $this->brief->say($context, $known), ['sentence' => 'Today could not be worked out just now.', 'tone' => 'busy', 'detail' => null, 'glance' => null, 'slip' => null]),
            'agents' => $context->properties->map(fn (Property $property): array => $this->agent(
                $property,
                $attention,
                $activity,
                $offline,
                $lines[(string) $property->getKey()] ?? null,
            ))->values()->all(),
            'attention' => $known->map(fn (Attention $item): array => $item->toArray())->values()->all(),
            'since_last_visit' => $attention === null ? null : $read('What changed', fn () => $this->brief->since($context, $known, $lastVisit), null),
            'stale' => [...$stale, ...$read('Connections', fn () => $this->old($context), [])],
            'live_ai' => $this->live($context),
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, Attention>|null  $attention
     * @param  Collection<string, array{activity: string, label: string, since: string}>|null  $activity
     * @param  array<string, string>|null  $offline
     * @param  array<string, mixed>|null  $says
     * @return array<string, mixed>
     */
    private function agent(Property $property, ?Collection $attention, ?Collection $activity, ?array $offline, ?array $says): array
    {
        $id = (string) $property->getKey();
        $brief = AgentBrief::fromSettings($property->settings);
        $mine = ($attention ?? collect())->filter(fn (Attention $item): bool => $item->property?->getKey() === $id);
        $urgent = $mine->first(fn (Attention $item): bool => $item->interrupts());
        $doing = $activity?->get($id);

        [$state, $label] = match (true) {
            $urgent !== null => ['needs_you', $urgent->title],
            $doing !== null => ['working', $doing['label']],
            $attention === null || $activity === null => ['unknown', 'Not known just now'],
            ($offline[$id] ?? null) !== null => ['disconnected', $offline[$id]],
            ! $brief->enabled => ['paused', 'Off. Drafts only'],
            AgentRoster::repliesOnItsOwn($brief) => ['on', 'On. Nothing waiting'],
            default => ['drafting_only', 'Drafts, you send'],
        };

        return [
            'property_id' => $id,
            'property_name' => $property->displayName(),
            'city' => $property->city,
            'agent_name' => $brief->botName,
            'initial' => $brief->initial() ?? mb_strtoupper(mb_substr($property->displayName(), 0, 1)),
            'avatar' => $brief->botAvatar,
            'avatar_url' => $brief->botAvatarUrl,
            'photo_url' => $property->coverPhoto?->url(),
            'color' => $property->color,
            'state' => $state,
            'state_label' => $label,
            'activity' => $doing['activity'] ?? null,
            'since' => $urgent !== null ? $urgent->since?->toIso8601String() : ($doing['since'] ?? null),
            // Its one line for the front of Home. Without it, the state is what is known.
            'says' => $says ?? ['level' => $urgent === null ? HomeLines::CALM : HomeLines::level($urgent), 'text' => $label, 'detail' => null, 'key' => $urgent?->key(), 'deadline_at' => null],
            'needs' => (int) $mine->sum(fn (Attention $item): int => $item->count),
        ];
    }

    /**
     * Properties whose every connection has stopped, so their agent cannot
     * hear from or reach a guest there.
     *
     * @return array<string, string>
     */
    private function offline(HomeContext $context): array
    {
        $rows = ChannelListing::query()
            ->with('account')
            ->whereIn('property_id', $context->ids())
            ->where('is_active', true)
            ->get()
            ->filter(fn (ChannelListing $listing): bool => $listing->account !== null)
            ->groupBy('property_id');

        return $rows
            ->filter(fn (Collection $listings): bool => $listings->every(fn (ChannelListing $listing): bool => in_array(
                $listing->account->status,
                [ChannelAccount::STATUS_ERROR, ChannelAccount::STATUS_DISCONNECTED],
                true,
            )))
            ->map(fn (Collection $listings): string => 'Not connected: '.Words::list($listings->map(fn (ChannelListing $listing): string => $listing->account->name)->unique()->values()->all()))
            ->all();
    }

    /**
     * Connections whose last good import is old: what they feed may be too.
     *
     * @return list<array{label: string, message: string}>
     */
    private function old(HomeContext $context): array
    {
        if ($this->access->restrictedPropertyIds($context->user, $context->organization) !== null) {
            return [];
        }

        return ChannelAccount::query()
            ->distribution()
            ->where('import_reservations', true)
            ->whereIn('status', [ChannelAccount::STATUS_CONNECTED, ChannelAccount::STATUS_ERROR])
            ->whereNotNull('last_pull_succeeded_at')
            ->where('last_pull_succeeded_at', '<', CarbonImmutable::now()->subHours(self::STALE_HOURS))
            ->orderBy('name')
            ->get()
            ->map(fn (ChannelAccount $account): array => [
                'label' => $account->name,
                'message' => 'Last updated '.Words::until($account->last_pull_succeeded_at).'. Bookings through it may be missing here.',
            ])
            ->values()
            ->all();
    }

    private function live(HomeContext $context): bool
    {
        return $context->properties->contains(fn (Property $property): bool => $this->providers->forProperty($property)->isLive());
    }
}
