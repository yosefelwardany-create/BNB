<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Models\ReplySuggestionInteraction;
use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One thing the agent might learn from a reply a person just sent.
 *
 * The moment a person sends a draft the agent wrote — as it stood, or after
 * changing it — is the moment they know best what the agent did not: the fact
 * they added, the detail they corrected. So they are asked then, with an entry
 * already written for them to fix or skip.
 *
 * The question to the model is the learning review's own
 * ({@see LearningReview}), asked about one exchange instead of a week of
 * threads: the guest's message, the agent's draft, what was actually sent,
 * and the property's knowledge base, scrubbed of the guest's details first and
 * everything that comes back scrubbed again. At most one suggestion comes
 * back, and only a new one: nothing when no model is behind the property (the
 * local providers only match keywords, which is not worth interrupting
 * somebody for), nothing when the model finds nothing, and nothing when the
 * fact is already written down or was turned down before.
 *
 * Writes nothing, sends nothing. Saving is the knowledge base's own endpoint,
 * after a click.
 */
final class ReplyLearning
{
    private const TEXT_LIMIT = 800;

    public function __construct(private readonly AIProviderRegistry $providers) {}

    /**
     * @return array{topic: string, content: string, kind: string, current_content: string|null}|null
     */
    public function suggest(Message $sent): ?array
    {
        $conversation = $sent->conversation;
        $property = $conversation?->property;

        // The agent's own words, sent on its own, teach it nothing it did not
        // already think; and a refused send reached nobody.
        if ($property === null || $sent->hasFailed() || in_array($sent->author_type, ['ai', 'system'], true)
            || $sent->automation_rule_id !== null || isset($sent->metadata['automatic_reply_to'])) {
            return null;
        }

        $provider = $this->providers->forProperty($property);

        if (! $provider->isLive()) {
            return null;
        }

        [$question, $draft, $handedOff] = $this->exchange($sent);
        $redactor = LearningRedactor::forConversation($conversation);
        $guest = Str::limit(trim($redactor->scrub((string) $question?->body)), self::TEXT_LIMIT);
        $staff = Str::limit(trim($redactor->scrub((string) $sent->body)), self::TEXT_LIMIT);

        if ($guest === '' || $staff === '') {
            return null;
        }

        $knowledge = PropertyKnowledgeEntry::query()
            ->where('property_id', $property->getKey())
            ->orderBy('topic_key')
            ->get();

        $exchange = ['ref' => 'T1', 'handed_off' => $handedOff, 'guest' => $guest, 'staff' => $staff];

        if ($draft !== null && trim($draft) !== '') {
            $exchange['agent_draft'] = Str::limit(trim($redactor->scrub($draft)), self::TEXT_LIMIT);
        }

        try {
            $result = $provider->proposeLearnings(new AILearningContext(
                propertyName: (string) ($property->display_name ?? $property->name),
                exchanges: [$exchange],
                knowledge: $knowledge->map(fn (PropertyKnowledgeEntry $entry): array => [
                    'topic' => $entry->topic,
                    'content' => $entry->content,
                ])->values()->all(),
                maxSuggestions: 1,
            ));
        } catch (Throwable $e) {
            // Unreachable, unconfigured or confused: the prompt is a nicety,
            // and its absence must never read as an error after a good send.
            Log::info('No learning was suggested after a sent reply.', [
                'message_id' => $sent->getKey(),
                'exception_type' => $e::class,
            ]);

            return null;
        }

        // Keyword matching is not a learning worth interrupting anybody for.
        if (! $result->usedModel) {
            return null;
        }

        foreach ($result->suggestions as $suggestion) {
            $found = $this->worthAsking($suggestion, $knowledge, $redactor, (string) $property->getKey());

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The guest message the reply answered, the draft it started from, and
     * whether the agent had handed the message over rather than answered it.
     *
     * @return array{0: Message|null, 1: string|null, 2: bool}
     */
    private function exchange(Message $sent): array
    {
        $noteId = $sent->metadata['held_draft_id'] ?? null;
        $note = is_string($noteId)
            ? Message::query()->where('conversation_id', $sent->conversation_id)->whereKey($noteId)->first()
            : null;
        $held = $note === null ? null : HeldDraft::of($note);

        if ($held !== null) {
            return [$this->message($sent, $held->forMessageId()) ?? $this->questionBefore($sent), $held->reply, true];
        }

        $interaction = ReplySuggestionInteraction::query()->where('sent_message_id', $sent->getKey())->first();

        if ($interaction !== null) {
            $picked = $interaction->picked_index === null ? null : ($interaction->options[$interaction->picked_index] ?? null);

            return [
                $this->message($sent, $interaction->guest_message_id) ?? $this->questionBefore($sent),
                is_string($picked) ? $picked : null,
                true,
            ];
        }

        return [$this->questionBefore($sent), null, false];
    }

    private function message(Message $sent, ?string $id): ?Message
    {
        return $id === null ? null : Message::query()
            ->where('conversation_id', $sent->conversation_id)
            ->where('direction', Message::INBOUND)
            ->whereKey($id)
            ->first();
    }

    private function questionBefore(Message $sent): ?Message
    {
        return Message::query()
            ->where('conversation_id', $sent->conversation_id)
            ->where('direction', Message::INBOUND)
            ->where('created_at', '<=', $sent->created_at ?? now())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Checked and scrubbed the way the learning review checks what comes back,
     * and kept only when it says something the knowledge base does not.
     *
     * @param  Collection<int, PropertyKnowledgeEntry>  $knowledge
     * @return array{topic: string, content: string, kind: string, current_content: string|null}|null
     */
    private function worthAsking(mixed $suggestion, Collection $knowledge, LearningRedactor $redactor, string $propertyId): ?array
    {
        if (! $suggestion instanceof AILearningSuggestion || ! in_array($suggestion->kind, AgentLearningProposal::kinds(), true)) {
            return null;
        }

        $topic = mb_substr(TeamKnowledge::tidy($redactor->scrub($suggestion->topic)), 0, 120);
        $content = mb_substr(trim($redactor->scrub($suggestion->content)), 0, 2000);
        $key = TeamKnowledge::topicKey($topic);

        if ($key === '' || $content === '') {
            return null;
        }

        // Already written down: under its own topic, or said in another entry.
        $wanted = self::fold($content);
        foreach ($knowledge as $entry) {
            if (str_contains(self::fold($entry->content), $wanted)) {
                return null;
            }
        }

        // Somebody turned exactly this down when the learning review proposed it.
        $rejected = AgentLearningProposal::query()
            ->where('property_id', $propertyId)
            ->where('fingerprint', AgentLearningProposal::fingerprint($topic, $content))
            ->where('status', AgentLearningProposal::STATUS_REJECTED)
            ->exists();

        if ($rejected) {
            return null;
        }

        $existing = $knowledge->first(fn (PropertyKnowledgeEntry $entry): bool => $entry->topic_key === $key);

        return [
            'topic' => $topic,
            'content' => $content,
            'kind' => $existing === null ? AgentLearningProposal::KIND_NEW_ENTRY : AgentLearningProposal::KIND_CHANGE_ENTRY,
            // Saving under an existing topic replaces that entry, so the
            // person sees what it says now before they do.
            'current_content' => $existing?->content,
        ];
    }

    /** The learning review's reading of "the same text": case and spacing aside. */
    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
