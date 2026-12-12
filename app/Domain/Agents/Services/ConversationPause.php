<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The agent, paused for one guest.
 *
 * A thread that has gone wrong — handed to a person, a guest unhappy enough
 * to leave a bad review, a complaint, a claim for money — is one where the
 * next cheerful automatic reply does the most damage. So while any of those
 * stands, the agent drafts and holds instead of sending: the person dealing
 * with the guest gets its draft to send, edit or put away, and the guest gets
 * nothing they did not mean to.
 *
 * Paused for three kinds of reason, each said the way it happened:
 *
 *  - by a person, by hand, with an optional note ("Paused by Ana: …");
 *  - an open hand-off ("Handed to a person: …"), which lifts on its own when a
 *    person answers or marks it handled;
 *  - the topics Review risk, Complaint or Money claim ("Review risk: …").
 *
 * Worked out when asked, never stored as a state of its own, so it can never
 * disagree with the hand-off and the topics it reads.
 *
 * A person can let the agent answer again. That records who and when, and
 * lifts the reasons standing at that moment — not every later one: a new
 * hand-off, a topic the thread did not have, or a guest writing about the same
 * topic again after it, pauses it again. Pausing by hand works whatever else
 * is going on.
 *
 * Only ever more cautious: a pause holds a reply the agent would have sent;
 * it never sends one the agent would have held. Nothing here reads or changes
 * the property's agent settings.
 */
class ConversationPause
{
    /** The topics that pause the agent, in the order their reasons are said. */
    public const TOPICS = [
        ThreadTopics::REVIEW_RISK,
        ThreadTopics::COMPLAINT,
        ThreadTopics::MONEY_CLAIM,
    ];

    /**
     * Whether a thread can have the agent paused at all: a guest thread on a
     * property, which is the only kind the agent answers.
     */
    public function applies(Conversation $conversation): bool
    {
        return $conversation->participant_type === 'guest' && $conversation->property_id !== null;
    }

    /**
     * What is pausing the agent for this guest now, most deliberate first: a
     * person's pause, then the topics, then a hand-off (often the result of
     * one of the others, so said last).
     *
     * `$evidenceTimes` is when the guest wrote each topic's words, when the
     * caller has already read them for many threads at once (the inbox list,
     * {@see AgentOnDuty}); left out, they are read here.
     *
     * @param  array<string, CarbonImmutable>|null  $evidenceTimes
     * @return list<array{kind: 'manual'|'topic'|'handoff', key: string, label: string, detail: string|null, text: string, since: string|null}>
     */
    public function reasons(Conversation $conversation, ?array $evidenceTimes = null): array
    {
        if (! $this->applies($conversation)) {
            return [];
        }

        $reasons = [];

        if ($conversation->agent_paused_at !== null) {
            $who = $conversation->agent_paused_by_id === null ? null : $conversation->agentPausedBy?->name;
            $label = $who === null || trim($who) === '' ? 'Paused by a person' : 'Paused by '.trim($who);
            $note = $this->clean($conversation->agent_pause_note);

            $reasons[] = $this->reason('manual', 'manual', $label, $note, $conversation->agent_paused_at);
        }

        foreach ($this->standingTopics($conversation, $evidenceTimes) as $topic => $since) {
            $reasons[] = $this->reason('topic', $topic, ThreadTopics::LABELS[$topic], $this->clean($conversation->topic_reasons[$topic] ?? null), $since);
        }

        if ($this->handoffStands($conversation)) {
            $reasons[] = $this->reason('handoff', 'handoff', 'Handed to a person', $this->clean($conversation->needs_human_reason), $conversation->needs_human_at);
        }

        return $reasons;
    }

    public function isPaused(Conversation $conversation): bool
    {
        return $this->reasons($conversation) !== [];
    }

    /**
     * The reason an automatic reply is held while paused, in one sentence for
     * the thread, or null when the agent is not paused for this guest.
     */
    public function holdReason(Conversation $conversation): ?string
    {
        $reasons = $this->reasons($conversation);

        if ($reasons === []) {
            return null;
        }

        $more = count($reasons) - 1;

        return Str::limit(sprintf(
            'The agent is paused for this guest — %s%s.',
            rtrim($reasons[0]['text'], '.'),
            $more > 0 ? sprintf(' (and %d more %s)', $more, $more === 1 ? 'reason' : 'reasons') : '',
        ), 480);
    }

    /**
     * The whole picture for the thread and the diagnostic.
     *
     * @return array{paused: bool, reasons: list<array<string, mixed>>, since: string|null, resumed: array{at: string, by: string|null}|null, answers_on_its_own: bool}|null
     */
    public function state(Conversation $conversation): ?array
    {
        if (! $this->applies($conversation)) {
            return null;
        }

        $reasons = $this->reasons($conversation);
        $since = collect($reasons)->pluck('since')->filter()->sort()->first();
        $conversation->loadMissing('property');
        $settings = $conversation->property?->settings;
        $brief = AgentBrief::fromSettings(is_array($settings) ? $settings : null);

        return [
            'paused' => $reasons !== [],
            'reasons' => $reasons,
            'since' => $since,
            'resumed' => $conversation->agent_resumed_at === null ? null : [
                'at' => $conversation->agent_resumed_at->toIso8601String(),
                'by' => $conversation->agent_resumed_by_id === null ? null : $conversation->agentResumedBy?->name,
            ],
            // Whether the property's agent sends on its own at all; a pause
            // only changes anything when it does.
            'answers_on_its_own' => $brief->enabled && $brief->automaticGuestReplies
                && is_string($settings['agent']['automatic_replies_since'] ?? null),
        ];
    }

    /**
     * A person pauses the agent for this guest, with an optional note.
     */
    public function pause(Conversation $conversation, User $user, ?string $note = null): Conversation
    {
        $conversation->forceFill([
            'agent_paused_at' => now(),
            'agent_paused_by_id' => $user->getKey(),
            'agent_pause_note' => $this->clean($note),
        ])->save();

        return $conversation->refresh();
    }

    /**
     * A person lets the agent answer this guest again.
     *
     * Lifts what is pausing it now: a pause by hand is cleared, and the open
     * hand-off and the topics are remembered as dealt with. Nothing else
     * changes — the hand-off is still open (a person still owes the guest an
     * answer until somebody marks it handled or replies), and the agent
     * answers from the guest's next message, not the one already held.
     */
    public function resume(Conversation $conversation, User $user): Conversation
    {
        if (! $this->isPaused($conversation)) {
            return $conversation;
        }

        $topics = array_values(array_intersect(self::TOPICS, array_filter((array) $conversation->topics, 'is_string')));

        $conversation->forceFill([
            'agent_paused_at' => null,
            'agent_paused_by_id' => null,
            'agent_pause_note' => null,
            'agent_resumed_at' => now(),
            'agent_resumed_by_id' => $user->getKey(),
            'agent_resume_lifted' => [
                'handoff' => $conversation->needs_human_at !== null,
                'topics' => $topics,
            ],
        ])->save();

        return $conversation->refresh();
    }

    /**
     * A new hand-off: whatever was lifted when the agent was let back in, a
     * hand-off made since is not it. Called by {@see Handoffs::flag()}.
     */
    public function forgetLiftedHandoff(Conversation $conversation): void
    {
        $lifted = $conversation->agent_resume_lifted;

        if (is_array($lifted) && ($lifted['handoff'] ?? false) === true) {
            $conversation->agent_resume_lifted = ['handoff' => false] + $lifted;
        }
    }

    /**
     * An open hand-off, unless a person let the agent back in while it was
     * already open and the agent has not handed over again since.
     */
    private function handoffStands(Conversation $conversation): bool
    {
        if ($conversation->needs_human_at === null) {
            return false;
        }

        $resumed = $conversation->agent_resumed_at;
        $lifted = $conversation->agent_resume_lifted;

        return ! ($resumed !== null && is_array($lifted) && ($lifted['handoff'] ?? false) === true
            && $conversation->needs_human_at->lessThanOrEqualTo($resumed));
    }

    /**
     * The pausing topics that stand, each with when the guest wrote the words
     * behind it (null when nothing they wrote points at it, as with a low
     * review score).
     *
     * A topic lifted when the agent was let back in stands again only when
     * the guest writes about it again afterwards.
     *
     * @param  array<string, CarbonImmutable>|null  $known
     * @return array<string, CarbonImmutable|null>
     */
    private function standingTopics(Conversation $conversation, ?array $known = null): array
    {
        $present = array_values(array_intersect(self::TOPICS, array_filter((array) $conversation->topics, 'is_string')));

        if ($present === []) {
            return [];
        }

        $times = $known ?? $this->evidenceTimes($conversation, $present);
        $resumed = $conversation->agent_resumed_at;
        $lifted = (array) ($conversation->agent_resume_lifted['topics'] ?? []);
        $standing = [];

        foreach ($present as $topic) {
            $at = $times[$topic] ?? null;
            $wasLifted = $resumed !== null && in_array($topic, $lifted, true);

            if (! $wasLifted || ($at !== null && $at->greaterThan($resumed))) {
                $standing[$topic] = $at ?? $conversation->classified_at;
            }
        }

        return $standing;
    }

    /**
     * When the guest wrote each topic's words: from the messages already
     * loaded with the thread, else in one query.
     *
     * @param  list<string>  $topics
     * @return array<string, CarbonImmutable>
     */
    private function evidenceTimes(Conversation $conversation, array $topics): array
    {
        $ids = [];

        foreach ($topics as $topic) {
            $id = $conversation->topic_evidence[$topic]['message_id'] ?? null;

            if (is_string($id) && $id !== '') {
                $ids[$topic] = $id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $messages = $conversation->relationLoaded('messages')
            ? $conversation->messages->whereIn('id', array_values($ids))
            : Message::query()->whereKey(array_values(array_unique($ids)))->get(['id', 'sent_at', 'created_at']);
        $at = $messages->mapWithKeys(fn (Message $message): array => [$message->getKey() => $message->sent_at ?? $message->created_at]);

        return array_filter(
            array_map(static fn (string $id): ?CarbonImmutable => $at->get($id) === null ? null : CarbonImmutable::instance($at->get($id)), $ids),
            static fn (?CarbonImmutable $time): bool => $time !== null,
        );
    }

    /**
     * @return array{kind: 'manual'|'topic'|'handoff', key: string, label: string, detail: string|null, text: string, since: string|null}
     */
    private function reason(string $kind, string $key, string $label, ?string $detail, ?\DateTimeInterface $since): array
    {
        return [
            'kind' => $kind,
            'key' => $key,
            'label' => $label,
            'detail' => $detail,
            'text' => $detail === null ? $label : $label.': '.$detail,
            'since' => $since === null ? null : CarbonImmutable::instance($since)->toIso8601String(),
        ];
    }

    private function clean(mixed $text): ?string
    {
        $text = is_string($text) ? trim($text) : '';

        return $text === '' ? null : Str::limit($text, 480);
    }
}
