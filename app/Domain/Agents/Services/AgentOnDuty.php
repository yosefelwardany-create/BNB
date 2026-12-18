<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Services\WhatsAppConnections;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Whether the property's agent is answering this guest on its own right now:
 * the inbox's glow on the agent's face.
 *
 * Not a new rule. It reads the gates the reply path already applies to a
 * conversation, in the order {@see BotReplyDiagnosis} reads them, and stops at
 * the first that says no:
 *
 *  - the property's agent is on, automatic guest replies are on and were
 *    switched on by somebody, some kind of answer may go out on its own, and
 *    the agent may send messages ({@see AutomaticGuestReplies::eligible()});
 *  - the conversation is an open guest thread on a property, on a room, with
 *    a channel thread that can be answered on a connected channel;
 *  - the agent is not paused for this guest ({@see ConversationPause}: a
 *    person's pause, an open hand-off — which is also where a held or failed
 *    reply ends up — or a Review risk, Complaint or Money claim);
 *  - the person who switched automatic replies on may still send messages
 *    for the property.
 *
 * Message-level gates (go-live, the latest message's own timing) are left out
 * on purpose: they decide whether one particular message is answered, not
 * whether the agent is on duty for the next one.
 *
 * Read-only, never stored. The list works it out for a whole page at once
 * ({@see forList()}) without a query per row: the settings come with the
 * page's property query ({@see selectSettings()}), and anything else it needs
 * is read once for the page and only when some row needs it.
 */
class AgentOnDuty
{
    /** Where the inbox list keeps the page's answers for its rows. */
    public const REQUEST_KEY = 'agent_on_duty';

    public const ACTIVE = 'active';

    /** @var array<string, bool> who may still send, by user and property */
    private array $authorizers = [];

    /** @var array<string, bool> whether each WhatsApp connection can send, by account */
    private array $whatsApp = [];

    public function __construct(
        private readonly ConversationPause $pauses,
        private readonly ChannelAdapterRegistry $adapters,
        private readonly AccessControl $access,
    ) {}

    /**
     * The agent settings the gates read, selected by name into a property
     * query that does not load the whole settings column (the inbox list's).
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function selectSettings(Builder $query): Builder
    {
        return $query
            ->selectRaw("settings->'agent'->>'automatic_guest_replies' AS agent_automatic_guest_replies")
            ->selectRaw("settings->'agent'->>'automatic_replies_since' AS agent_automatic_replies_since")
            ->selectRaw("settings->'agent'->>'automatic_replies_authorized_by' AS agent_automatic_replies_authorized_by")
            ->selectRaw("settings->'agent'->'auto_send' AS agent_auto_send")
            ->selectRaw("settings->'agent'->'may_do' AS agent_may_do");
    }

    /**
     * One conversation, as the opened thread shows it.
     *
     * @return array{active: bool, code: string, reason: string}
     */
    public function of(Conversation $conversation): array
    {
        $conversation->loadMissing('property');

        return $this->evaluate($conversation, fn (): array => $this->pauses->reasons($conversation), function (string $userId): ?User {
            return User::query()->find($userId);
        });
    }

    /**
     * A page of the inbox list, keyed by conversation id, in a fixed number
     * of queries whatever the page's size: none when no row gets as far as
     * the pause or the person who switched replies on.
     *
     * @param  iterable<Conversation>  $conversations
     * @return array<string, array{active: bool, code: string, reason: string}>
     */
    public function forList(iterable $conversations): array
    {
        $rows = Collection::make($conversations)->values();

        // The rows that get past the settings and the thread: only these
        // need to know about pauses and the person who switched replies on.
        $candidates = $rows->filter(fn (Conversation $conversation): bool => $this->before($conversation) === null);

        $times = $this->evidenceTimesFor($candidates);
        $paused = $candidates->filter(fn (Conversation $conversation): bool => $conversation->agent_paused_by_id !== null
            && ! $conversation->relationLoaded('agentPausedBy'));

        if ($paused->isNotEmpty()) {
            (new EloquentCollection($paused->all()))->load('agentPausedBy');
        }

        $authorizerIds = $candidates
            ->map(fn (Conversation $conversation): ?string => $this->settingsOf($conversation->property)['automatic_replies_authorized_by'])
            ->filter(fn (?string $id): bool => $id !== null)
            ->unique()
            ->values();

        $users = null;
        $loadUsers = function () use (&$users, $authorizerIds): Collection {
            return $users ??= $authorizerIds->isEmpty()
                ? collect()
                : User::query()->whereIn('id', $authorizerIds->all())->get()->keyBy(fn (User $user): string => (string) $user->getKey());
        };

        $states = [];

        foreach ($rows as $conversation) {
            $states[(string) $conversation->getKey()] = $this->evaluate(
                $conversation,
                fn (): array => $this->pauses->reasons($conversation, $times[(string) $conversation->getKey()] ?? []),
                fn (string $userId): ?User => $loadUsers()->get($userId),
            );
        }

        return $states;
    }

    /**
     * @param  callable(): list<array<string, mixed>>  $pauseReasons
     * @param  callable(string): ?User  $user
     * @return array{active: bool, code: string, reason: string}
     */
    private function evaluate(Conversation $conversation, callable $pauseReasons, callable $user): array
    {
        $stopped = $this->before($conversation);

        if ($stopped !== null) {
            return $stopped;
        }

        $reasons = $pauseReasons();

        if ($reasons !== []) {
            $first = $reasons[0];
            $reason = match ($first['kind'] ?? null) {
                'manual' => (string) $first['label'],
                'handoff' => 'Paused: handed to a person',
                default => 'Paused: '.$first['label'],
            };

            return $this->state('paused', $reason);
        }

        $property = $conversation->property;
        $settings = $this->settingsOf($property);
        $actor = $settings['automatic_replies_authorized_by'] === null ? null : $user($settings['automatic_replies_authorized_by']);

        if ($property === null || $actor === null || ! $this->maySend($actor, $property)) {
            return $this->state('authorizer', 'Automatic replies need switching on again');
        }

        return ['active' => true, 'code' => self::ACTIVE, 'reason' => 'Agent is answering this guest'];
    }

    /**
     * The gates that need nothing but the row itself and its property's
     * settings, or null when it passes them all.
     *
     * @return array{active: bool, code: string, reason: string}|null
     */
    private function before(Conversation $conversation): ?array
    {
        $property = $conversation->relationLoaded('property') ? $conversation->property : null;

        if ($conversation->property_id === null || $property === null) {
            return $this->state('no_property', 'No property agent for this conversation');
        }

        if ($conversation->participant_type !== 'guest') {
            return $this->state('not_guest', 'The agent only answers guests');
        }

        if (isset($conversation->metadata[ChannelMessageImporter::NEEDS_ROOM])) {
            return $this->state('needs_room', 'Waiting for a room to be chosen');
        }

        $settings = $this->settingsOf($property);
        $brief = AgentBrief::fromSettings(['agent' => $settings['brief']]);

        if (! $brief->enabled) {
            return $this->state('agent_off', 'Agent is switched off');
        }

        if (! $brief->automaticGuestReplies || $settings['automatic_replies_since'] === null) {
            return $this->state('auto_replies_off', 'Automatic replies are off');
        }

        if ($brief->autoSend === []) {
            return $this->state('nothing_auto_send', 'Nothing is set to be sent on its own');
        }

        if (! in_array('send_message', $brief->mayDo, true)) {
            return $this->state('may_not_send', 'The agent may not send messages');
        }

        if ($conversation->status !== Conversation::STATUS_OPEN) {
            return $this->state('not_open', sprintf('Conversation is %s', $conversation->status));
        }

        if (empty($conversation->external_thread_id)) {
            return $this->state('no_thread', 'No channel thread to reply in');
        }

        try {
            // A WhatsApp thread is answered through the connected number.
            $live = $conversation->channel === WhatsApp::CHANNEL
                ? $this->whatsApp[(string) $conversation->channel_account_id] ??= app(WhatsAppConnections::class)->canSend(app(WhatsAppConnections::class)->forConversation($conversation))
                : $this->adapters->has((string) $conversation->channel) && $this->adapters->make((string) $conversation->channel)->isLive();
        } catch (Throwable) {
            $live = false;
        }

        if (! $live) {
            return $this->state('channel_not_live', 'Channel is not connected for sending');
        }

        return null;
    }

    /**
     * What the gates read from the property's agent settings, from the whole
     * settings column when it was loaded, else from the columns
     * {@see selectSettings()} and the list's own face-and-name query added.
     *
     * @return array{brief: array<string, mixed>, automatic_replies_since: string|null, automatic_replies_authorized_by: string|null}
     */
    private function settingsOf(?Property $property): array
    {
        if ($property === null) {
            return ['brief' => [], 'automatic_replies_since' => null, 'automatic_replies_authorized_by' => null];
        }

        if (array_key_exists('settings', $property->getAttributes())) {
            $agent = is_array($property->settings['agent'] ?? null) ? $property->settings['agent'] : [];
        } else {
            $agent = [
                'enabled' => filter_var($property->getAttribute('agent_enabled'), FILTER_VALIDATE_BOOLEAN),
                'automatic_guest_replies' => filter_var($property->getAttribute('agent_automatic_guest_replies'), FILTER_VALIDATE_BOOLEAN),
                'automatic_replies_since' => $property->getAttribute('agent_automatic_replies_since'),
                'automatic_replies_authorized_by' => $property->getAttribute('agent_automatic_replies_authorized_by'),
                'auto_send' => $this->decodeList($property->getAttribute('agent_auto_send')),
                'may_do' => $this->decodeList($property->getAttribute('agent_may_do')),
            ];
        }

        $since = $agent['automatic_replies_since'] ?? null;
        $by = $agent['automatic_replies_authorized_by'] ?? null;

        return [
            'brief' => $agent,
            'automatic_replies_since' => is_string($since) && $since !== '' ? $since : null,
            'automatic_replies_authorized_by' => is_string($by) && $by !== '' ? $by : null,
        ];
    }

    /** @return list<mixed> */
    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * Whether the person who switched automatic replies on may still send
     * messages for this property, as {@see AutomaticGuestReplies::eligible()}
     * asks it. Once per person and property.
     */
    private function maySend(User $actor, Property $property): bool
    {
        $key = $actor->getKey().':'.$property->getKey();

        return $this->authorizers[$key] ??= $actor->isActive()
            && Gate::forUser($actor)->allows('update', $property)
            && $this->access->allows($actor, 'messages.send', $property->organization_id);
    }

    /**
     * When the guest wrote each pausing topic's words, for every candidate
     * row that needs it, in one query.
     *
     * @param  Collection<int, Conversation>  $conversations
     * @return array<string, array<string, CarbonImmutable>>
     */
    private function evidenceTimesFor(Collection $conversations): array
    {
        $wanted = [];

        foreach ($conversations as $conversation) {
            $topics = array_intersect(ConversationPause::TOPICS, array_filter((array) $conversation->topics, 'is_string'));

            foreach ($topics as $topic) {
                $id = $conversation->topic_evidence[$topic]['message_id'] ?? null;

                if (is_string($id) && $id !== '') {
                    $wanted[(string) $conversation->getKey()][$topic] = $id;
                }
            }
        }

        if ($wanted === []) {
            return [];
        }

        $at = Message::query()
            ->whereKey(array_values(array_unique(array_merge(...array_values(array_map('array_values', $wanted))))))
            ->get(['id', 'sent_at', 'created_at'])
            ->mapWithKeys(fn (Message $message): array => [(string) $message->getKey() => $message->sent_at ?? $message->created_at]);

        $times = [];

        foreach ($wanted as $conversationId => $topics) {
            foreach ($topics as $topic => $messageId) {
                $time = $at->get($messageId);

                if ($time !== null) {
                    $times[$conversationId][$topic] = CarbonImmutable::instance($time);
                }
            }
        }

        return $times;
    }

    /**
     * @return array{active: bool, code: string, reason: string}
     */
    private function state(string $code, string $reason): array
    {
        return ['active' => false, 'code' => $code, 'reason' => $reason];
    }
}
