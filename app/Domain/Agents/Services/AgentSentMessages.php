<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Enums\AgentCapability;
use App\Domain\Agents\Models\AgentAction;
use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the agents said, day by day, and each message with what it answered.
 *
 * "Sent by an agent" means an outbound message in a property's thread that the
 * agent wrote: one it sent on its own, a held draft a person sent, or a reply
 * an approved action sent. All three are marked `is_ai_generated` (an
 * automatic reply is also `author_type = ai`), and all three are words a guest
 * read that a model wrote, so all three count; the log says which way each
 * went out. Notes, and messages a person wrote, never count.
 *
 * Days are the account's own calendar days, so a reply at 23:30 in Lisbon is
 * counted on the day the host remembers it, not the day UTC says.
 *
 * Read-only.
 */
final class AgentSentMessages
{
    /** How a message's preview, and what it answered, are cut. */
    private const PREVIEW = 240;

    /**
     * Agent-written outbound messages in property threads, in the period.
     *
     * @param  list<string>|null  $restricted  property ids the person may see, or null for all
     */
    public function query(CarbonImmutable $from, CarbonImmutable $until, ?array $restricted, ?string $propertyId): Builder
    {
        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.direction', Message::OUTBOUND)
            ->where('messages.is_internal_note', false)
            ->where(fn (Builder $query) => $query
                ->where('messages.is_ai_generated', true)
                ->orWhere('messages.author_type', 'ai'))
            ->whereNotNull('conversations.property_id')
            ->when($restricted !== null, fn (Builder $query) => $query->whereIn('conversations.property_id', $restricted))
            ->when($propertyId !== null, fn (Builder $query) => $query->where('conversations.property_id', $propertyId))
            ->whereRaw('COALESCE(messages.sent_at, messages.created_at) >= ?', [$from->utc()])
            ->whereRaw('COALESCE(messages.sent_at, messages.created_at) < ?', [$until->utc()]);
    }

    /**
     * Counts per day and agent, every day of the period listed even when
     * nothing was sent, so a quiet day reads as zero rather than missing.
     *
     * @return array{days: list<array{date: string, total: int, by_agent: array<string, int>}>, agents: list<array{property_id: string, property_name: string, agent_name: string|null, total: int}>}
     */
    public function counts(Builder $query, CarbonImmutable $from, CarbonImmutable $until, string $timezone): array
    {
        $rows = (clone $query)
            ->selectRaw('conversations.property_id as property_id')
            ->selectRaw('DATE(COALESCE(messages.sent_at, messages.created_at) AT TIME ZONE ?) as day', [$timezone])
            ->selectRaw('COUNT(*) as sent')
            ->groupByRaw('1, 2')
            ->toBase()
            ->get();

        $byDay = [];
        $byAgent = [];

        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);
            $byDay[$day][(string) $row->property_id] = (int) $row->sent;
            $byAgent[(string) $row->property_id] = ($byAgent[(string) $row->property_id] ?? 0) + (int) $row->sent;
        }

        $days = [];

        foreach (CarbonPeriod::create($from->toDateString(), $until->subDay()->toDateString()) as $date) {
            $key = $date->toDateString();
            $counts = $byDay[$key] ?? [];
            $days[] = ['date' => $key, 'total' => array_sum($counts), 'by_agent' => (object) $counts];
        }

        $properties = Property::query()->whereKey(array_keys($byAgent))->get(['id', 'name', 'settings'])->keyBy('id');

        $agents = collect($byAgent)
            ->map(fn (int $total, string $id): array => [
                'property_id' => $id,
                'property_name' => (string) ($properties->get($id)?->name ?? 'A property'),
                'agent_name' => $this->agentName($properties->get($id)),
                'total' => $total,
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        return ['days' => $days, 'agents' => $agents];
    }

    /**
     * One page of the log, newest first, each with what it answered.
     */
    public function page(Builder $query, int $perPage, int $page): LengthAwarePaginator
    {
        $paginator = (clone $query)
            ->select('messages.*')
            ->with(['conversation.property:id,name,settings', 'conversation.guest', 'conversation.owner', 'conversation.reservation', 'approvedBy'])
            ->orderByRaw('COALESCE(messages.sent_at, messages.created_at) DESC')
            ->orderByDesc('messages.id')
            ->paginate($perPage, ['messages.*'], 'page', $page);

        $messages = new Collection($paginator->items());
        $answered = $this->answered($messages);

        $paginator->setCollection($messages->map(fn (Message $message): array => $this->present($message, $answered->get($message->getKey()))));

        return $paginator;
    }

    /**
     * @param  array{kind: string, text: string, at: string|null}|null  $answering
     * @return array<string, mixed>
     */
    private function present(Message $message, ?array $answering): array
    {
        $conversation = $message->conversation;
        $property = $conversation?->property;
        $delivery = $message->metadata['delivery'] ?? [];
        $landed = in_array($message->status, ['sent', 'delivered', 'read'], true);
        $byHand = ($message->metadata['delivered_by_hand'] ?? false) === true;
        $simulated = ! $byHand && is_array($delivery) && ($delivery['simulated'] ?? false) === true;

        return [
            'id' => $message->getKey(),
            'sent_at' => ($message->sent_at ?? $message->created_at)?->toIso8601String(),
            'property' => $property === null ? null : ['id' => $property->getKey(), 'name' => $property->name],
            'agent_name' => $this->agentName($property),
            'conversation' => $conversation === null ? null : [
                'id' => $conversation->getKey(),
                'title' => $conversation->displayTitle(),
                'participant_type' => $conversation->participant_type,
                'url' => '/inbox?conversation='.$conversation->getKey(),
            ],
            'preview' => $message->preview(self::PREVIEW),
            // sent, simulated (written but nothing left Habitat) or failed.
            'delivery' => match (true) {
                ! $landed => 'failed',
                $simulated => 'simulated',
                default => 'sent',
            },
            // on_its_own, approved (a person sent its draft) or action (an
            // approved proposal of the agent's sent it).
            'how' => match (true) {
                isset($message->metadata['automatic_reply_to']) || $message->author_type === 'ai' => 'on_its_own',
                $message->ai_provider === 'agent' && $message->approved_by_id === null => 'action',
                default => 'approved',
            },
            'approved_by' => $message->approvedBy?->name,
            'answering' => $answering,
        ];
    }

    /**
     * What each message was answering: the guest message it replied to when it
     * says so (an automatic reply, a held draft), the action that sent it, or
     * else the last message the other side sent before it in the thread.
     *
     * A few queries for the page, never one per row.
     *
     * @param  Collection<int, Message>  $messages
     * @return Collection<string, array{kind: string, text: string, at: string|null}>
     */
    private function answered(Collection $messages): Collection
    {
        if ($messages->isEmpty()) {
            return new Collection;
        }

        // Held drafts: the note keeps which guest message it was drafted for.
        $noteIds = $messages->map(fn (Message $m): ?string => is_string($m->metadata['held_draft_id'] ?? null) ? $m->metadata['held_draft_id'] : null)
            ->filter()->unique()->values();
        $draftFor = $noteIds->isEmpty() ? collect() : Message::query()->whereKey($noteIds)->get()
            ->mapWithKeys(fn (Message $note): array => [$note->getKey() => HeldDraft::of($note)?->forMessageId()]);

        $direct = $messages->map(fn (Message $m): ?string => $m->metadata['automatic_reply_to']
            ?? $draftFor->get((string) ($m->metadata['held_draft_id'] ?? '')))
            ->filter()->unique()->values();

        // Every inbound message in the threads involved, for the ones that
        // carry no pointer back: the last one before the reply.
        $inbound = Message::query()
            ->where('is_internal_note', false)
            ->where(fn (Builder $query) => $query
                ->whereKey($direct)
                ->orWhere(fn (Builder $q) => $q
                    ->where('direction', Message::INBOUND)
                    ->whereIn('conversation_id', $messages->pluck('conversation_id')->unique()->values())
                    ->where('created_at', '>=', $messages->min(fn (Message $m) => $m->created_at)?->subDays(30) ?? now()->subDays(30))))
            ->get(['id', 'conversation_id', 'direction', 'body', 'channel', 'is_internal_note', 'created_at', 'sent_at']);

        $byId = $inbound->keyBy('id');
        $byThread = $inbound->where('direction', Message::INBOUND)->groupBy('conversation_id');

        // Sent by an approved proposal of the agent's: the proposal is the
        // event. It keeps the channel's id for the message it sent.
        $references = $messages->pluck('external_message_id')->filter()->unique()->values();
        $actions = $references->isEmpty() ? collect() : AgentAction::query()
            ->where('capability', AgentCapability::SendMessage->value)
            ->whereIn('external_reference', $references)
            ->get(['id', 'conversation_id', 'summary', 'external_reference', 'created_at'])
            ->keyBy(fn (AgentAction $action): string => $action->conversation_id.'|'.$action->external_reference);

        return $messages->mapWithKeys(function (Message $message) use ($byId, $byThread, $draftFor, $actions): array {
            $pointer = $message->metadata['automatic_reply_to'] ?? $draftFor->get((string) ($message->metadata['held_draft_id'] ?? ''));
            $question = is_string($pointer) ? $byId->get($pointer) : null;
            $at = $message->sent_at ?? $message->created_at;

            $action = $message->external_message_id === null ? null : $actions->get($message->conversation_id.'|'.$message->external_message_id);

            if ($question === null && $action !== null) {
                return [$message->getKey() => [
                    'kind' => 'event',
                    'text' => Str::limit((string) $action->summary, self::PREVIEW),
                    'at' => $action->created_at?->toIso8601String(),
                ]];
            }

            $question ??= $byThread->get($message->conversation_id, collect())
                ->filter(fn (Message $in): bool => $in->created_at !== null && $at !== null && $in->created_at->lte($at))
                ->sortByDesc(fn (Message $in): string => $in->created_at->toIso8601String().$in->getKey())
                ->first();

            return [$message->getKey() => $question === null ? null : [
                'kind' => 'message',
                'text' => $question->preview(self::PREVIEW),
                'at' => ($question->sent_at ?? $question->created_at)?->toIso8601String(),
            ]];
        });
    }

    private function agentName(?Property $property): ?string
    {
        return $property === null ? null : AgentBrief::fromSettings($property->settings)->botName;
    }
}
