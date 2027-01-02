<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AttentionQueue;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Reservations\Services\ChangeRequestSummary;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What needs a person, read from live records each time it is asked.
 *
 * Grouped by property and kind, so three guests waiting at one flat are one
 * item of three. Only a waiting guest, an arrival to an unchecked apartment
 * and a booking change come forward; the rest waits quietly in the list.
 *
 * A conversation counts only for what happened after go-live, by the inbox
 * queue's own rules: imported history never raises an alert here.
 */
class HomeAttention
{
    /** How long before check-in an unchecked apartment comes forward. */
    public const ARRIVAL_HOURS = 6;

    /** The reasons in the inbox queue that mean a guest is waiting for a person. */
    private const WAITING = [
        AttentionQueue::NEEDS_HELP,
        AttentionQueue::COMPLAINT,
        AttentionQueue::MONEY_CLAIM,
        AttentionQueue::REVIEW_RISK,
        AttentionQueue::WAITING,
    ];

    public function __construct(private readonly HomeStays $stays, private readonly AccessControl $access) {}

    /**
     * Everything that needs somebody, most pressing first.
     *
     * @return Collection<int, Attention>
     */
    public function for(HomeContext $context): Collection
    {
        if ($context->properties->isEmpty()) {
            return collect();
        }

        return collect()
            ->concat($this->guests($context))
            ->concat($this->arrivals($context))
            ->concat($this->changes($context))
            ->concat($this->approvals($context))
            ->concat($this->learning($context))
            ->concat($this->reviews($context))
            ->concat($this->connections($context))
            ->sort(fn (Attention $a, Attention $b): int => $this->rank($a) <=> $this->rank($b))
            ->values();
    }

    public function find(HomeContext $context, string $key): ?Attention
    {
        return $this->for($context)->first(fn (Attention $item): bool => $item->key() === $key);
    }

    /**
     * Conversations waiting for a person, longest first.
     *
     * @return Collection<int, Conversation>
     */
    public function waiting(HomeContext $context): Collection
    {
        if (! $context->can('messages.view') || $context->properties->isEmpty()) {
            return collect();
        }

        $queue = new AttentionQueue(GoLive::at());
        $predicates = array_intersect_key($queue->predicates(), array_flip(self::WAITING));
        $sql = implode(' OR ', array_map(static fn (array $one): string => '('.$one[0].')', $predicates));

        return $queue->withReasons(Conversation::query()
            ->with(['guest', 'reservation'])
            ->whereIn('conversations.property_id', $context->ids())
            ->inbox()
            ->whereRaw('('.$sql.')', array_merge(...array_map(static fn (array $one): array => $one[1], array_values($predicates)))))
            ->limit(200)
            ->get();
    }

    /** What the guest is waiting for, in a few plain words. */
    public static function why(Conversation $conversation): string
    {
        $keys = array_column(AttentionQueue::reasonsOf($conversation) ?? [], 'key');

        return match (true) {
            in_array(AttentionQueue::NEEDS_HELP, $keys, true) => $conversation->needs_human_reason === null
                ? 'The agent handed this to a person.'
                : Str::limit(trim($conversation->needs_human_reason), 180),
            in_array(AttentionQueue::COMPLAINT, $keys, true) => 'This reads as a complaint, and nobody has answered.',
            in_array(AttentionQueue::MONEY_CLAIM, $keys, true) => 'This is about money, and nobody has answered.',
            in_array(AttentionQueue::REVIEW_RISK, $keys, true) => 'This guest mentions a review, and nobody has answered.',
            default => 'Nobody has answered yet.',
        };
    }

    public static function waitingSince(Conversation $conversation): ?CarbonImmutable
    {
        return $conversation->isAwaitingReply() ? $conversation->last_inbound_at : $conversation->needs_human_at;
    }

    /** @return Collection<int, Attention> */
    private function guests(HomeContext $context): Collection
    {
        return $this->waiting($context)
            ->groupBy('property_id')
            ->map(function (Collection $threads, string $propertyId) use ($context): Attention {
                $first = $threads->sortBy(fn (Conversation $thread): int => self::waitingSince($thread)?->getTimestamp() ?? PHP_INT_MAX)->first();
                $since = self::waitingSince($first);
                $count = $threads->count();

                return new Attention(
                    kind: Attention::GUEST_WAITING,
                    severity: Attention::INTERRUPT,
                    property: $context->property($propertyId),
                    title: $count === 1 ? $first->displayTitle().' is waiting for a person' : $count.' guests are waiting for a person',
                    explanation: self::why($first)
                        .($since === null ? '' : ' Waiting since '.Words::until($since).'.')
                        .($count === 1 ? '' : ' '.$first->displayTitle().' has waited longest.'),
                    href: $count === 1 ? '/inbox?conversation='.$first->getKey() : '/inbox?filter='.AttentionQueue::FILTER,
                    records: array_values(array_unique([$first->getKey(), ...$threads->pluck('id')->values()->all()])),
                    count: $count,
                    since: $since,
                );
            })
            ->values();
    }

    /**
     * Guests arriving soon, or already due, at an apartment whose photo check
     * says it is not ready.
     *
     * @return Collection<int, Attention>
     */
    private function arrivals(HomeContext $context): Collection
    {
        if (! $context->can('reservations.view') || ! $context->can('inspections.manage|inspections.perform')) {
            return collect();
        }

        $soon = CarbonImmutable::now()->addHours(self::ARRIVAL_HOURS);

        return $this->stays->arrivals($context->properties)
            ->concat($this->stays->arrivals($context->properties, 1))
            ->filter(fn (Reservation $arrival): bool => $arrival->arrivalMoment()->lessThanOrEqualTo($soon))
            ->map(fn (Reservation $arrival): array => [$arrival, $this->stays->readiness($arrival)])
            // Only a switched-on photo check says "unchecked"; a place without
            // one is not known, which is no reason to interrupt anybody.
            ->filter(fn (array $pair): bool => $pair[1]['state'] === HomeStays::NOT_READY && $pair[1]['task'] === null)
            ->groupBy(fn (array $pair): string => $pair[0]->property_id)
            ->map(function (Collection $pairs, string $propertyId) use ($context): Attention {
                /** @var Reservation $arrival */
                [$arrival, $readiness] = $pairs->first();
                $property = $context->property($propertyId);

                return new Attention(
                    kind: Attention::UNCHECKED_ARRIVAL,
                    severity: Attention::INTERRUPT,
                    property: $property,
                    title: HomeStays::checkInWords($arrival).', and the apartment is unchecked',
                    explanation: HomeStays::guest($arrival).' arrives at '.Words::localTime($arrival->arrivalMoment(), $property).'. '.$readiness['reason'].$this->rooms($readiness['check']),
                    href: $readiness['check'] === null ? '/turnovers/photo-checks' : '/turnovers/photo-checks?check='.$readiness['check']->getKey(),
                    records: $pairs->map(fn (array $pair): string => $pair[0]->getKey())->values()->all(),
                    count: $pairs->count(),
                    deadline: $arrival->arrivalMoment(),
                );
            })
            ->values();
    }

    /** Which rooms hold it up: " The kitchen photo needs another look." */
    private function rooms(?PhotoCheck $check): string
    {
        $rooms = $check === null ? [] : $check->shots()->with('angle')->orderBy('id')->get()
            // The last photo of each angle is the one that counts.
            ->keyBy('photo_angle_id')
            ->filter(fn (PhotoShot $shot): bool => in_array($shot->status, [PhotoShot::FAIL, PhotoShot::RETAKE, PhotoShot::UNCHECKED], true) && $shot->angle !== null)
            ->map(fn (PhotoShot $shot): string => mb_strtolower($shot->angle->room))
            ->unique()->values()->all();

        return match (count($rooms)) {
            0 => '',
            1 => " The {$rooms[0]} photo needs another look.",
            default => ' The '.Words::list($rooms, 4).' photos need another look.',
        };
    }

    /** @return Collection<int, Attention> */
    private function changes(HomeContext $context): Collection
    {
        return $this->pendingChanges($context)
            ->groupBy(fn (ReservationAlterationRequest $request): string => $request->reservation->property_id)
            ->map(function (Collection $requests, string $propertyId) use ($context): Attention {
                $first = $requests->first();
                $count = $requests->count();
                $guest = HomeStays::guest($first->reservation);

                return new Attention(
                    kind: Attention::CHANGE_REQUEST,
                    severity: Attention::INTERRUPT,
                    property: $context->property($propertyId),
                    title: $count === 1 ? $guest.' asked to change a booking' : $count.' booking changes await a decision',
                    explanation: $guest.': '.ChangeRequestSummary::line($first).'.',
                    href: '/reservations?search='.$first->reservation->confirmation_code,
                    records: $requests->pluck('id')->values()->all(),
                    count: $count,
                    since: $first->received_at ?? $first->created_at,
                );
            })
            ->values();
    }

    /** @return Collection<int, ReservationAlterationRequest> */
    public function pendingChanges(HomeContext $context): Collection
    {
        if (! $context->can('reservations.view') || $context->properties->isEmpty()) {
            return collect();
        }

        return ReservationAlterationRequest::query()
            ->with(['reservation.guest', 'reservation.property'])
            ->where('status', ReservationAlterationRequest::PENDING)
            ->where('is_history', false)
            ->whereHas('reservation', fn (Builder $query) => $query->whereIn('property_id', $context->ids()))
            ->orderBy('received_at')
            ->orderBy('id')
            ->limit(100)
            ->get();
    }

    /** @return Collection<int, Attention> */
    private function approvals(HomeContext $context): Collection
    {
        return $this->grouped(
            $this->openActions($context),
            $context,
            fn (Collection $actions, Property $property): Attention => new Attention(
                kind: Attention::AGENT_APPROVAL,
                severity: Attention::QUIET,
                property: $property,
                title: AgentNames::speaker($property).' asks to do '.Words::count($actions->count(), 'thing'),
                explanation: Str::limit((string) $actions->first()->summary, 180).' Nothing runs until somebody approves it.',
                href: '/agent?property='.$property->getKey().'&section=approvals',
                records: $actions->pluck('id')->values()->all(),
                count: $actions->count(),
                deadline: $actions->first()->expires_at,
            ),
        );
    }

    /** @return Collection<int, AgentAction> */
    public function openActions(HomeContext $context): Collection
    {
        if (! $context->can('properties.view') || $context->properties->isEmpty()) {
            return collect();
        }

        return AgentAction::query()
            ->awaitingApproval()
            ->whereIn('property_id', $context->ids())
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit(200)
            ->get();
    }

    /** @return Collection<int, Attention> */
    private function learning(HomeContext $context): Collection
    {
        return $this->grouped(
            $this->proposals($context),
            $context,
            fn (Collection $proposals, Property $property): Attention => new Attention(
                kind: Attention::LEARNING,
                severity: Attention::QUIET,
                property: $property,
                title: Words::spelled($proposals->count(), 'suggestion').' to learn',
                explanation: Str::limit((string) ($proposals->first()->summary ?? $proposals->first()->topic), 180).' Nothing is learned until somebody approves it.',
                href: '/agent?property='.$property->getKey().'&section=learning',
                records: $proposals->pluck('id')->values()->all(),
                count: $proposals->count(),
            ),
        );
    }

    /** @return Collection<int, AgentLearningProposal> */
    public function proposals(HomeContext $context): Collection
    {
        if (! $context->can('properties.view') || $context->properties->isEmpty()) {
            return collect();
        }

        return AgentLearningProposal::query()
            ->open()
            ->whereIn('property_id', $context->ids())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
    }

    /** @return Collection<int, Attention> */
    private function reviews(HomeContext $context): Collection
    {
        return $this->grouped(
            $this->reviewsWaiting($context),
            $context,
            fn (Collection $reviews, Property $property): Attention => new Attention(
                kind: Attention::REVIEWS,
                severity: Attention::QUIET,
                property: $property,
                title: Words::spelled($reviews->count(), 'review').' without a reply',
                explanation: 'The newest came '.Words::until($reviews->first()->submitted_at ?? $reviews->first()->created_at).'.',
                href: $reviews->count() === 1 ? '/reviews?review='.$reviews->first()->getKey() : '/reviews',
                records: $reviews->pluck('id')->values()->all(),
                count: $reviews->count(),
            ),
        );
    }

    /** @return Collection<int, Review> */
    public function reviewsWaiting(HomeContext $context): Collection
    {
        if (! $context->can('reviews.view|reservations.view') || $context->properties->isEmpty()) {
            return collect();
        }

        // The Reviews screen can be set to cover some properties only.
        $covered = ReviewPreference::selectedPropertyIds();

        return Review::query()
            ->awaitingResponse()
            ->whereIn('property_id', $covered === null ? $context->ids() : array_values(array_intersect($covered, $context->ids())))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
    }

    /**
     * Connections that stopped working. They belong to the whole account, so
     * they are told only to Habitat, and only to somebody who sees all of it.
     *
     * @return Collection<int, Attention>
     */
    private function connections(HomeContext $context): Collection
    {
        if (! $context->scope->isHabitat()
            || ! $context->can('channels.view|channels.manage')
            || $this->access->restrictedPropertyIds($context->user, $context->organization) !== null) {
            return collect();
        }

        $broken = ChannelAccount::query()->where('status', ChannelAccount::STATUS_ERROR)->orderBy('id')->get();

        return $broken->isEmpty() ? collect() : collect([new Attention(
            kind: Attention::CHANNEL_ERROR,
            severity: Attention::QUIET,
            property: null,
            title: $broken->count() === 1 ? $broken->first()->name.' stopped working' : $broken->count().' connections stopped working',
            explanation: 'Bookings, prices or messages through it may be out of date until it is connected again.',
            href: '/channels',
            records: $broken->pluck('id')->values()->all(),
            count: $broken->count(),
        )]);
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $rows
     * @param  callable(Collection<int, T>, Property): Attention  $describe
     * @return Collection<int, Attention>
     */
    private function grouped(Collection $rows, HomeContext $context, callable $describe): Collection
    {
        return $rows->groupBy('property_id')
            ->map(fn (Collection $group, string $propertyId): Attention => $describe($group, $context->property($propertyId)))
            ->values();
    }

    /** @return array{int, int, int, string} */
    private function rank(Attention $item): array
    {
        return [
            $item->interrupts() ? 0 : 1,
            // An arrival is ranked by when the guest is at the door; a guest
            // who is waiting already is as pressing as somebody due now.
            $item->deadline !== null && $item->interrupts()
                ? max(0, (int) ceil(($item->deadline->getTimestamp() - time()) / 3600))
                : match ($item->kind) {
                    Attention::GUEST_WAITING => 1,
                    Attention::CHANGE_REQUEST => 3,
                    Attention::CHANNEL_ERROR => 4,
                    Attention::AGENT_APPROVAL => 5,
                    Attention::REVIEWS => 6,
                    default => 7,
                },
            $item->since?->getTimestamp() ?? PHP_INT_MAX,
            $item->key(),
        ];
    }
}
