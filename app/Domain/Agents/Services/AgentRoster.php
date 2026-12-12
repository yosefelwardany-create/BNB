<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Enums\PropertyStatus;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every agent somebody may see, as the hub's cards need them.
 *
 * One card per property: its face, its name, whether it is on, who answers for
 * it, what about it is waiting on a person, and how its other switches are set
 * (inquiry pre-approval, learning, review replies). Built from a fixed handful
 * of queries however many properties there are — the properties, the
 * hand-offs, the knowledge approvals, the channels, the learning and review
 * settings, and nothing per card — because this is the first thing the Agents
 * page loads and a portfolio of forty flats must not mean forty round trips.
 */
class AgentRoster
{
    /** How many of each kind of notable item a card carries. */
    public const ITEMS_PER_KIND = 5;

    public const STATUS_ON = 'on';

    public const STATUS_OFF = 'off';

    public const STATUS_DRAFTING_ONLY = 'drafting_only';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    /** @var array<string, string> Provider names, looked up once per key. */
    private array $providerNames = [];

    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly InquiryAutoApproval $preapproval,
    ) {}

    /**
     * @param  list<string>|null  $restricted  The member's property restriction, null for none.
     * @param  bool  $withThreads  Whether to name the threads behind the counts (needs inbox access).
     * @return list<array<string, mixed>>
     */
    public function list(?array $restricted, bool $withThreads): array
    {
        $properties = Property::query()
            ->visibleTo($restricted)
            // The same set the Agents page has always offered: archived places
            // are out of circulation and their agents answer nobody.
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name', 'internal_name', 'city', 'status', 'settings']);

        if ($properties->isEmpty()) {
            return [];
        }

        $ids = $properties->modelKeys();
        $handoffs = $this->handoffs($ids);
        $approvals = $this->approvals($ids);

        // The other switches the multi-select bar offers, read once for every
        // card: what each is set to now, so a confirmation can say what will
        // change.
        $preapprovalUnsupported = $this->preapproval->unsupportedForMany($properties);
        $learning = AgentLearningSetting::query()->whereIn('property_id', $ids)->pluck('enabled', 'property_id');
        $reviewModes = ReviewReplySetting::query()->whereIn('property_id', $ids)->pluck('mode', 'property_id');

        return $properties->map(function (Property $property) use ($handoffs, $approvals, $withThreads, $preapprovalUnsupported, $learning, $reviewModes): array {
            $brief = AgentBrief::fromSettings($property->settings);
            $threads = $handoffs->get($property->getKey(), collect());

            $notable = [
                'held' => $this->block($threads->get('held'), $withThreads),
                'errors' => $this->block($threads->get('errors'), $withThreads),
                'handoffs' => $this->block($threads->get('handoffs'), $withThreads),
                // A proposal is the agent's own words about the property, never
                // a guest's, so these are named for anybody who can see the card.
                'approvals' => $this->block($approvals->get($property->getKey()), true),
            ];
            $notable['total'] = array_sum(array_column($notable, 'count'));

            $waiting = $notable['held']['count'] + $notable['errors']['count'] + $notable['handoffs']['count'];

            return [
                'property_id' => $property->getKey(),
                'property' => [
                    'id' => $property->getKey(),
                    'name' => $property->name,
                    'city' => $property->city,
                    'status' => $property->status instanceof PropertyStatus ? $property->status->value : (string) $property->status,
                ],
                'name' => $brief->botName,
                'initial' => $brief->initial(),
                'avatar' => $brief->botAvatar,
                'avatar_url' => $brief->botAvatarUrl,
                'enabled' => $brief->enabled,
                'automatic_replies' => $brief->automaticGuestReplies,
                'auto_send' => $brief->autoSend,
                'replies_on_its_own' => self::repliesOnItsOwn($brief),
                // Why a switched-on automatic reply is not actually replying,
                // so the card can say so rather than show a reassuring "on".
                'auto_reply_blocker' => $this->blocker($brief),
                'provider' => $this->provider($brief),
                'status' => self::status($brief, $waiting),
                'notable' => $notable,
                'inquiry_preapproval' => [
                    'enabled' => $this->preapproval->enabledFor($property),
                    'supported' => ($preapprovalUnsupported[$property->getKey()] ?? null) === null,
                    'unsupported_reason' => $preapprovalUnsupported[$property->getKey()] ?? null,
                ],
                'learning' => ['enabled' => (bool) ($learning[$property->getKey()] ?? false)],
                'review_replies' => ['mode' => (string) ($reviewModes[$property->getKey()] ?? ReviewReplySetting::OFF)],
            ];
        })->values()->all();
    }

    /**
     * The one word on the card.
     *
     * In this order, and the order is the rule:
     *
     *  1. `needs_attention` — at least one of this property's conversations was
     *     handed to a person and no person has answered it yet (`needs_human_at`
     *     is set): the agent held its reply, could not send it, or handed the
     *     thread over for another reason. First, because a guest waiting on
     *     somebody outranks how the agent happens to be configured, and this is
     *     the one an operator acts on. Knowledge approvals do not count: nobody
     *     is waiting on those.
     *  2. `off` — the agent is switched off. It still drafts for a person.
     *  3. `on` — switched on, and automatic replies are live: the switch is on,
     *     at least one subject is chosen, and it may send messages. The same
     *     three things the reply job reads from the brief, so "on" means it
     *     will answer a guest by itself.
     *  4. `drafting_only` — switched on, but automatic replies are not live, so
     *     every reply waits for a person to send it.
     */
    public static function status(AgentBrief $brief, int $waitingOnAPerson): string
    {
        return match (true) {
            $waitingOnAPerson > 0 => self::STATUS_NEEDS_ATTENTION,
            ! $brief->enabled => self::STATUS_OFF,
            self::repliesOnItsOwn($brief) => self::STATUS_ON,
            default => self::STATUS_DRAFTING_ONLY,
        };
    }

    /**
     * Whether this agent will answer a guest without a person reading it first.
     */
    public static function repliesOnItsOwn(AgentBrief $brief): bool
    {
        return $brief->enabled
            && $brief->automaticGuestReplies
            && $brief->autoSend !== []
            && in_array(AgentCapability::SendMessage->value, $brief->mayDo, true);
    }

    private function blocker(AgentBrief $brief): ?string
    {
        if (! $brief->automaticGuestReplies || self::repliesOnItsOwn($brief)) {
            return null;
        }

        return match (true) {
            ! $brief->enabled => 'Automatic replies are switched on, but the agent is off.',
            $brief->autoSend === [] => 'Automatic replies are switched on, but no subject is chosen.',
            default => 'Automatic replies are switched on, but it is not allowed to send messages.',
        };
    }

    /**
     * Who answers, named once per provider rather than once per card.
     *
     * @return array{key: string, name: string, is_default: bool}
     */
    private function provider(AgentBrief $brief): array
    {
        $key = $brief->provider !== null && $this->providers->has($brief->provider)
            ? $brief->provider
            : $this->providers->default()->key();

        $this->providerNames[$key] ??= $this->providers->make($key)->displayName();

        return [
            'key' => $key,
            'name' => $key === 'bot' && $brief->botName !== null ? $brief->botName : $this->providerNames[$key],
            'is_default' => $brief->provider === null,
        ];
    }

    /**
     * @param  Collection<int, object>|null  $rows
     * @return array{count: int, items: list<array<string, mixed>>}
     */
    private function block(?Collection $rows, bool $named): array
    {
        if ($rows === null || $rows->isEmpty()) {
            return ['count' => 0, 'items' => []];
        }

        return [
            'count' => (int) $rows->first()->total,
            'items' => $named ? $rows->map(fn (object $row): array => $row->item)->values()->all() : [],
        ];
    }

    /**
     * Conversations handed to a person and not answered by one, by property and kind.
     *
     * One statement: each thread's latest bot receipt decides its kind — the
     * agent held its reply, the reply failed, or it was handed over for some
     * other reason — the same reading the inbox's attention list makes. Only
     * the newest few of each kind come back, with the full count beside them.
     *
     * @param  list<string>  $ids
     * @return Collection<string, Collection<string, Collection<int, object>>>
     */
    private function handoffs(array $ids): Collection
    {
        $receipt = Message::query()
            ->selectRaw("messages.metadata->'automatic_reply'->>'status'")
            ->whereColumn('messages.conversation_id', 'conversations.id')
            ->where('messages.direction', Message::INBOUND)
            ->whereNotNull('messages.metadata->automatic_reply')
            ->orderByRaw('COALESCE(messages.sent_at, messages.created_at) DESC')
            ->orderByDesc('messages.id')
            ->limit(1);

        $handed = Conversation::query()
            ->whereNotNull('conversations.needs_human_at')
            ->whereIn('conversations.property_id', $ids)
            ->leftJoin('guests', 'guests.id', '=', 'conversations.guest_id')
            ->select([
                'conversations.id', 'conversations.property_id',
                'conversations.needs_human_at', 'conversations.needs_human_reason',
                'guests.first_name', 'guests.last_name',
            ])
            ->selectSub($receipt, 'receipt');

        $kinded = DB::query()->fromSub($handed, 'handed')
            ->select('handed.*')
            ->selectRaw("CASE WHEN receipt = 'held' THEN 'held' WHEN receipt = 'failed' THEN 'errors' ELSE 'handoffs' END AS kind");

        $ranked = DB::query()->fromSub($kinded, 'kinded')
            ->select('kinded.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY property_id, kind ORDER BY needs_human_at DESC, id DESC) AS position')
            ->selectRaw('COUNT(*) OVER (PARTITION BY property_id, kind) AS total');

        return DB::query()->fromSub($ranked, 'ranked')
            ->where('position', '<=', self::ITEMS_PER_KIND)
            ->orderBy('position')
            ->get()
            ->map(function (object $row): object {
                $row->item = [
                    'conversation_id' => $row->id,
                    'guest' => $this->guestName($row->first_name, $row->last_name),
                    'reason' => $row->needs_human_reason === null ? null : Str::limit(trim($row->needs_human_reason), 160),
                    'at' => CarbonImmutable::parse($row->needs_human_at)->toIso8601String(),
                ];

                return $row;
            })
            ->groupBy(['property_id', 'kind']);
    }

    /**
     * Knowledge the agent would like to learn, waiting for a yes.
     *
     * @param  list<string>  $ids
     * @return Collection<string, Collection<int, object>>
     */
    private function approvals(array $ids): Collection
    {
        $ranked = AgentLearningProposal::query()
            ->open()
            ->whereIn('property_id', $ids)
            ->select(['id', 'property_id', 'topic', 'summary', 'created_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY property_id ORDER BY created_at DESC, id DESC) AS position')
            ->selectRaw('COUNT(*) OVER (PARTITION BY property_id) AS total');

        return DB::query()->fromSub($ranked, 'ranked')
            ->where('position', '<=', self::ITEMS_PER_KIND)
            ->orderBy('position')
            ->get()
            ->map(function (object $row): object {
                $row->item = [
                    'proposal_id' => $row->id,
                    'topic' => $row->topic,
                    'summary' => $row->summary === null ? null : Str::limit(trim($row->summary), 160),
                    'at' => $row->created_at === null ? null : CarbonImmutable::parse($row->created_at)->toIso8601String(),
                ];

                return $row;
            })
            ->groupBy('property_id');
    }

    /**
     * "Maria G." — enough to recognise a thread, and never a contact detail.
     *
     * Imports sometimes put an address where a name belongs, so anything that
     * looks like one is dropped rather than shown.
     */
    private function guestName(?string $first, ?string $last): ?string
    {
        $first = trim((string) $first);
        $last = trim((string) $last);

        if ($first === '' || str_contains($first, '@')) {
            return null;
        }

        return $last === '' || str_contains($last, '@')
            ? $first
            : $first.' '.mb_strtoupper(mb_substr($last, 0, 1)).'.';
    }
}
