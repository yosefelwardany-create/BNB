<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What the agent does about a guest's photo, once it has been read.
 *
 * Three outcomes, by what the photo shows:
 *
 *  - **A device or appliance** (a thermostat, a lock keypad): the guest most
 *    likely wants to know how to use it. The property's knowledge base is
 *    searched for the matching how-to (guest-safe entries only), and the
 *    agent's suggested replies are written from it, saying which entry they
 *    used. With no entry, the suggestions say so and give no instructions.
 *  - **Damage, a missing item, or something dirty**: handed to a person,
 *    exactly as the agent hands a thread over when it holds a reply (the
 *    hand-off pauses the agent for this guest until a person answers), with a
 *    courteous holding reply among the suggestions and a ticket prepared for
 *    the thread to offer. The ticket is a draft: no task exists until a person
 *    creates it. Where the property's agent is not answering guests, or is
 *    paused for this one, a person already has the thread: no hand-off is
 *    raised, and the ticket is still offered on the photo.
 *  - **Anything else**, or anything the model was not sure of (below
 *    {@see MIN_CONFIDENCE}): context only. The agent sees what was read; no
 *    hand-off, no ticket.
 *
 * Never sends anything, never messages a guest, never changes the property's
 * agent settings. Acts once per file, and only on a file that arrived after
 * go-live ({@see AttachmentReadings} decides that).
 */
class PhotoTriage
{
    /** Below this a reading only adds context. */
    public const MIN_CONFIDENCE = 0.6;

    /** What a person is handed, with a ticket prepared. */
    public const ESCALATE = [
        AIAttachmentReading::DAMAGE,
        AIAttachmentReading::MISSING_ITEM,
        AIAttachmentReading::CLEANLINESS,
    ];

    /** Words that say nothing about what a how-to is for. */
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'this', 'that', 'photo', 'picture', 'image', 'guest', 'room', 'unit', 'how', 'use',
        'using', 'what', 'from', 'into', 'some', 'small', 'large', 'white', 'black', 'wall', 'panel', 'close', 'view',
    ];

    /**
     * What is kept on the reading for later: the how-to the agent is
     * pointed at, and a ticket draft for a confident escalation.
     */
    public function prepare(AttachmentReading $reading, MessageAttachment $row): void
    {
        if (! $reading->isRead()) {
            return;
        }

        $conversation = $row->conversation;
        $property = $conversation?->property ?? $conversation?->reservation?->property;
        $updates = [];

        if ($reading->category === AIAttachmentReading::USAGE_QUESTION && $property !== null) {
            $entry = $this->howTo($property, $reading);

            if ($entry !== null) {
                $updates['knowledge_entry_id'] = $entry->getKey();
                $updates['knowledge_topic'] = $entry->topic;
            }
        }

        if ($this->isConfident($reading) && in_array($reading->category, self::ESCALATE, true) && $conversation !== null) {
            $updates['ticket_draft'] = $this->ticketDraft($reading, $row, $conversation);
        }

        if ($updates !== []) {
            $reading->forceFill($updates)->save();
        }
    }

    /**
     * Act on a confident reading of a guest's photo: suggestions written
     * from it, and for damage a hand-off. Once per file.
     */
    public function act(AttachmentReading $reading, MessageAttachment $row): void
    {
        if ($reading->triaged_at !== null || ! $reading->isRead() || $reading->origin !== AttachmentReading::ORIGIN_GUEST) {
            return;
        }

        $conversation = $row->conversation;
        $message = $row->message;

        if (! $this->isConfident($reading) || $conversation === null || $message === null
            || $message->direction !== Message::INBOUND || $conversation->participant_type !== 'guest'
            || ($conversation->property_id === null && $conversation->reservation?->property_id === null)) {
            return;
        }

        $escalate = in_array($reading->category, self::ESCALATE, true);

        if (! $escalate && $reading->category !== AIAttachmentReading::USAGE_QUESTION) {
            return;
        }

        $message->setRelation('conversation', $conversation);

        if ($escalate && $conversation->needs_human_at === null && $this->agentAnswers($conversation, $message)
            && ! app(ConversationPause::class)->isPaused($conversation)) {
            // The same hand-off the agent makes when it holds a reply: on the
            // conversation, counted in the inbox, pausing the agent for this
            // guest until a person answers. It queues the suggestions too.
            // Not where the agent is not answering this guest at all (off for
            // the property, or paused here): a person already has it, and the
            // ticket is still offered on the photo.
            app(Handoffs::class)->flag($conversation, $this->handoffReason($reading), $message, ReplySuggestion::TRIGGER_PHOTO);
        }

        // Suggestions prepared before the photo was read are prepared again
        // with it; ones a person already used or put away are left alone.
        app(ReplySuggestions::class)->refresh($message, ReplySuggestion::TRIGGER_PHOTO, $reading->read_at);

        $reading->forceFill(['triaged_at' => now()])->save();
    }

    /**
     * The guest-safe knowledge entry that best matches what the photo shows,
     * by its subject and keywords; null when nothing does.
     */
    public function howTo(Property $property, AttachmentReading $reading): ?PropertyKnowledgeEntry
    {
        $terms = $this->terms($reading);

        if ($terms === []) {
            return null;
        }

        $phrase = mb_strtolower(trim((string) $reading->subject));
        $best = null;
        $bestScore = 0;

        $entries = PropertyKnowledgeEntry::query()
            ->where('organization_id', $property->organization_id)
            ->where('property_id', $property->getKey())
            ->where('guest_safe', true)
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get(['id', 'organization_id', 'property_id', 'topic', 'content', 'updated_at']);

        foreach ($entries as $entry) {
            $topic = mb_strtolower($entry->topic);
            $content = mb_strtolower($entry->content);
            $score = $phrase !== '' && str_contains($topic, $phrase) ? 6 : 0;

            foreach ($terms as $term) {
                $score += (str_contains($topic, $term) ? 3 : 0) + (str_contains($content, $term) ? 1 : 0);
            }

            if ($score > $bestScore) {
                $best = $entry;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * What the agent is told about the newest guest photo it is answering,
     * from its reading; null when there is nothing worth saying.
     *
     * @param  list<AttachmentReading>  $readings  of the guest message being answered
     */
    public function guidance(array $readings, ?Property $property): ?string
    {
        $lines = [];

        foreach ($readings as $reading) {
            if (! $reading->isRead() || ! $this->isConfident($reading) || $reading->origin !== AttachmentReading::ORIGIN_GUEST) {
                continue;
            }

            $subject = $reading->subject ?? 'something in the property';

            if ($reading->category === AIAttachmentReading::USAGE_QUESTION) {
                $entry = $reading->knowledge_entry_id === null || $property === null ? null : PropertyKnowledgeEntry::query()
                    ->where('property_id', $property->getKey())
                    ->where('guest_safe', true)
                    ->whereKey($reading->knowledge_entry_id)
                    ->first();

                $lines[] = $entry !== null
                    ? sprintf(
                        'The guest\'s photo appears to show the %s, and they most likely want to know how to use it. The property\'s '
                        .'knowledge base has a how-to under "%s": %s Explain it from that entry, and say these are the property\'s own instructions.',
                        $subject,
                        $entry->topic,
                        json_encode(Str::limit($entry->content, 1500), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    )
                    : sprintf(
                        'The guest\'s photo appears to show the %s, and they most likely want to know how to use it. The property\'s '
                        .'knowledge base has no how-to for it: do not invent instructions. Say the team will send them shortly.',
                        $subject,
                    );

                continue;
            }

            if (in_array($reading->category, self::ESCALATE, true)) {
                $lines[] = sprintf(
                    'The guest\'s photo appears to show %s: %s The team has been told. Reply courteously: thank them for the photo, '
                    .'apologise for the trouble, and say the team has been told and will follow up. Do not promise compensation, a refund '
                    .'or a time, and do not suggest the guest caused it.',
                    match ($reading->category) {
                        AIAttachmentReading::DAMAGE => 'damage ('.$subject.')',
                        AIAttachmentReading::MISSING_ITEM => 'something missing ('.$subject.')',
                        default => 'a cleanliness problem ('.$subject.')',
                    },
                    trim((string) $reading->summary),
                );
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    public function isConfident(AttachmentReading $reading): bool
    {
        return (float) $reading->confidence >= self::MIN_CONFIDENCE;
    }

    /**
     * A ticket a person can create in one click: kind, title, description and
     * priority from what the photo shows, and the property, unit and booking
     * the conversation is about.
     *
     * @return array<string, mixed>
     */
    public function ticketDraft(AttachmentReading $reading, MessageAttachment $row, Conversation $conversation): array
    {
        $reservation = $conversation->reservation;
        $subject = $reading->subject ?? $row->name ?? 'photo from the guest';
        $kind = $reading->category === AIAttachmentReading::DAMAGE ? TaskKind::Maintenance : TaskKind::Cleaning;

        return [
            'kind' => $kind->value,
            'title' => Str::limit(match ($reading->category) {
                AIAttachmentReading::DAMAGE => 'Damage: '.$subject,
                AIAttachmentReading::MISSING_ITEM => 'Missing: '.$subject,
                default => 'Cleaning: '.$subject,
            }, 250),
            'description' => Str::limit(trim(implode("\n\n", array_filter([
                $reading->summary,
                'Reported with a photo in the guest conversation.',
            ]))), 4900),
            'priority' => ($reading->category === AIAttachmentReading::DAMAGE ? TaskPriority::High : TaskPriority::Normal)->value,
            'property_id' => $conversation->property_id ?? $reservation?->property_id,
            'unit_id' => $reservation?->unit_id,
            'reservation_id' => $conversation->reservation_id,
        ];
    }

    /**
     * Whether this property's agent answers guests, and did when the message
     * arrived: read exactly as the suggestions read it.
     */
    private function agentAnswers(Conversation $conversation, Message $message): bool
    {
        $property = $conversation->property;
        $since = $property?->settings['agent']['automatic_replies_since'] ?? null;
        $at = $message->sent_at ?? $message->created_at;

        return $property !== null
            && AgentBrief::fromSettings($property->settings)->enabled
            && is_string($since)
            && $at !== null
            && $at->greaterThanOrEqualTo(CarbonImmutable::parse($since));
    }

    private function handoffReason(AttachmentReading $reading): string
    {
        $subject = $reading->subject ?? 'it';

        return match ($reading->category) {
            AIAttachmentReading::DAMAGE => sprintf('The guest sent a photo that appears to show damage: %s.', $subject),
            AIAttachmentReading::MISSING_ITEM => sprintf('The guest sent a photo that appears to show something missing: %s.', $subject),
            default => sprintf('The guest sent a photo that appears to show a cleanliness problem: %s.', $subject),
        };
    }

    /**
     * @return list<string>
     */
    private function terms(AttachmentReading $reading): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(implode(' ', [
            (string) $reading->subject,
            ...array_map('strval', (array) ($reading->keywords ?? [])),
        ]))) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, self::STOPWORDS, true),
        )));
    }
}
