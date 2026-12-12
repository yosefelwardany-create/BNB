<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\PhotoTriage;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\Contracts\ReadsAttachments;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Integrations\DataObjects\AIAttachmentReading;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Jobs\ReadMessageAttachment;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\AttachmentTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What the agent saw in the photos and files on a conversation.
 *
 * ## When a file is read
 *
 * In the background, never in a web request: when a guest's or the team's
 * file arrives on a conversation after go-live ({@see GoLive}), when a person
 * attaches one in the composer, and when a person presses "Read again".
 * Anything that arrived before go-live is history and is never read unless a
 * person asks, and then nothing is done about it beyond the reading itself:
 * no hand-off, no suggestion.
 *
 * ## How often
 *
 * Once per attachment. The unique index on the reading's attachment id is the
 * guarantee; the claim here is the courtesy. A person can ask again, a few
 * times, not in quick succession.
 *
 * ## What it never does
 *
 * Describe a file nobody looked at. A provider that cannot see writes a
 * reading that says so, and the thread shows that sentence instead of a
 * summary. Nor does a reading send anything: what it changes is what the
 * agent is shown next, and what a person is offered ({@see PhotoTriage}).
 */
class AttachmentReadings
{
    /** How many times one file may be read in all. */
    public const MAX_ATTEMPTS = 5;

    /** How soon after the last reading a person may ask again. */
    public const COOLDOWN_SECONDS = 30;

    /** A claim older than this belongs to a worker that died. */
    private const STALE_MINUTES = 10;

    /** What is kept of the words read off a file. */
    private const TEXT_LIMIT = 4000;

    public function __construct(
        private readonly MessageAttachments $attachments,
        private readonly AIProviderRegistry $providers,
    ) {}

    /**
     * Read a file that just arrived, in the background, if it arrived after
     * go-live and has not been read.
     */
    public function queueArrived(MessageAttachment $row): void
    {
        $at = $this->arrivedAt($row);

        if ($at === null || $at->lessThan(GoLive::at())) {
            return;
        }

        if (AttachmentReading::query()->where('message_attachment_id', $row->getKey())->exists()) {
            return;
        }

        ReadMessageAttachment::dispatch((string) $row->getKey(), (string) $row->organization_id)->afterCommit();
    }

    /**
     * Read it again, because a person asked. Refused, with the reason, when
     * it would be a loop.
     *
     * @throws ValidationException
     */
    public function requestRead(Conversation $conversation, AttachmentEntry $entry, User $by): AttachmentReading
    {
        $row = $this->attachments->rowFor($conversation, $entry);

        if ($row === null) {
            throw ValidationException::withMessages(['attachment' => 'This file cannot be read: it is no longer on the conversation.']);
        }

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->getKey())->first();

        if ($reading !== null) {
            $working = $reading->status === AttachmentReading::STATUS_PENDING
                && ($reading->started_at === null || $reading->started_at->greaterThan(now()->subMinutes(self::STALE_MINUTES)));

            if ($working) {
                return $reading;
            }

            if ($reading->attempts >= self::MAX_ATTEMPTS) {
                throw ValidationException::withMessages(['attachment' => sprintf('This file has been read %d times already.', $reading->attempts)]);
            }

            if ($reading->updated_at !== null && $reading->updated_at->greaterThan(now()->subSeconds(self::COOLDOWN_SECONDS))) {
                throw ValidationException::withMessages(['attachment' => 'This file was read moments ago. Try again in a minute.']);
            }

            $reading->forceFill([
                'status' => AttachmentReading::STATUS_PENDING,
                'started_at' => null,
                'error' => null,
                'requested_by_id' => $by->getKey(),
            ])->save();
        } else {
            $reading = $this->create($row, ['requested_by_id' => $by->getKey()]);
        }

        ReadMessageAttachment::dispatch((string) $row->getKey(), (string) $row->organization_id, manual: true)->afterCommit();

        return $reading->refresh();
    }

    /**
     * Read one file: the queued job's whole work.
     */
    public function read(string $attachmentId, bool $manual = false): ?AttachmentReading
    {
        $row = MessageAttachment::query()
            ->with(['conversation.property', 'conversation.reservation', 'message'])
            ->find($attachmentId);

        if ($row === null || $row->conversation === null) {
            return null;
        }

        $at = $this->arrivedAt($row);
        $current = $at !== null && $at->greaterThanOrEqualTo(GoLive::at());

        // History is never read on its own; only a person can ask.
        if (! $manual && ! $current) {
            return null;
        }

        $reading = $this->claim($row, $manual);

        if ($reading === null) {
            return AttachmentReading::query()->where('message_attachment_id', $row->getKey())->first();
        }

        $provider = $this->providerFor($row->conversation);

        try {
            $result = $this->ask($provider, $row);
        } catch (AttachmentUnavailable $unavailable) {
            return $this->fail($reading, $unavailable->getMessage(), $provider);
        } catch (AIProviderUnavailableException $unavailable) {
            return $this->fail($reading, Str::limit($unavailable->getMessage(), 400), $provider);
        } catch (Throwable $exception) {
            // The class only: a message can carry a guest's words, and this
            // reason is shown in the thread.
            Log::warning('An attachment could not be read.', [
                'attachment_id' => $row->getKey(),
                'exception_type' => $exception::class,
            ]);

            return $this->fail($reading, sprintf('The file could not be read (%s).', class_basename($exception)), $provider);
        }

        $reading->forceFill([
            'status' => $result->read ? AttachmentReading::STATUS_READ : AttachmentReading::STATUS_NOT_READ,
            'summary' => $result->read ? $result->summary : null,
            'extracted_text' => $result->read && $result->extractedText !== null ? Str::limit($result->extractedText, self::TEXT_LIMIT) : null,
            'category' => $result->read ? $result->category : null,
            'subject' => $result->read ? $result->subject : null,
            'keywords' => $result->read ? $result->keywords : null,
            'confidence' => $result->read ? round($result->confidence, 3) : null,
            'provider' => $result->provider !== '' ? $result->provider : $provider->key(),
            'is_live' => $result->read,
            'error' => $result->read ? null : ($result->note ?? 'The file was not read.'),
            'read_at' => now(),
            'knowledge_entry_id' => null,
            'knowledge_topic' => null,
            'ticket_draft' => null,
        ])->save();

        $triage = app(PhotoTriage::class);
        $triage->prepare($reading, $row);

        // What the agent does about it: only for a file that is not history.
        if ($current) {
            $triage->act($reading, $row);
        }

        return $reading->refresh();
    }

    /**
     * Every reading and ticket on a conversation's files, for the thread: one
     * query each, whatever the number of files.
     *
     * @return array{readings: array<string, array<string, mixed>>, tickets: array<string, array<string, mixed>>}
     */
    public function insights(Conversation $conversation): array
    {
        $readings = AttachmentReading::query()
            ->where('conversation_id', $conversation->getKey())
            ->get();

        $tickets = AttachmentTask::query()
            ->where('conversation_id', $conversation->getKey())
            ->with('task:id,reference,title,status,kind')
            ->get()
            ->filter(fn (AttachmentTask $link): bool => $link->task !== null);

        return [
            'readings' => $readings
                ->mapWithKeys(fn (AttachmentReading $reading): array => [(string) $reading->message_attachment_id => $this->present($reading)])
                ->all(),
            'tickets' => $tickets
                ->mapWithKeys(fn (AttachmentTask $link): array => [(string) $link->message_attachment_id => self::ticket($link)])
                ->all(),
        ];
    }

    /**
     * One reading as the thread shows it.
     *
     * @return array<string, mixed>
     */
    public function present(AttachmentReading $reading): array
    {
        $confident = $reading->isRead() && (float) $reading->confidence >= PhotoTriage::MIN_CONFIDENCE;

        return [
            'id' => $reading->getKey(),
            'attachment_id' => $reading->message_attachment_id,
            'message_id' => $reading->message_id,
            'status' => $reading->status,
            'origin' => $reading->origin,
            'summary' => $reading->isRead() ? $reading->summary : null,
            'extracted_text' => $reading->isRead() ? $reading->extracted_text : null,
            'category' => $reading->category,
            'subject' => $reading->subject,
            'confidence' => $reading->confidence,
            'confident' => $confident,
            'is_live' => $reading->is_live,
            'provider' => $reading->provider,
            'error' => $reading->error,
            'knowledge' => $reading->knowledge_topic === null ? null : [
                'id' => $reading->knowledge_entry_id,
                'topic' => $reading->knowledge_topic,
            ],
            'ticket_draft' => $reading->ticket_draft,
            'read_at' => $reading->read_at?->toIso8601String(),
            'attempts' => $reading->attempts,
            'can_read_again' => $reading->attempts < self::MAX_ATTEMPTS
                && ! ($reading->status === AttachmentReading::STATUS_PENDING
                    && ($reading->started_at === null || $reading->started_at->greaterThan(now()->subMinutes(self::STALE_MINUTES)))),
        ];
    }

    /**
     * What a ticket created from a file is shown as.
     *
     * @return array<string, mixed>
     */
    public static function ticket(AttachmentTask $link): array
    {
        $task = $link->task;

        return [
            'attachment_id' => $link->message_attachment_id,
            'task_id' => $link->task_id,
            'reference' => $task?->reference,
            'title' => $task?->title,
            'status' => $task?->status?->value,
            'kind' => $task?->kind?->value,
        ];
    }

    /**
     * Which photo, if any, the suggestions for a guest message were prepared
     * with, said in a sentence for the suggestion cards: the how-to from the
     * knowledge base they used, or that there was none. Null when no reading
     * was available when they were prepared.
     */
    public function basisFor(ReplySuggestion $suggestion): ?string
    {
        if ($suggestion->generated_at === null || $suggestion->status !== ReplySuggestion::STATUS_READY) {
            return null;
        }

        $reading = AttachmentReading::query()
            ->where('message_id', $suggestion->guest_message_id)
            ->where('status', AttachmentReading::STATUS_READ)
            ->where('read_at', '<=', $suggestion->generated_at)
            ->orderByDesc('read_at')
            ->first();

        if ($reading === null) {
            return null;
        }

        $subject = $reading->subject ?? 'what the guest photographed';
        $confident = (float) $reading->confidence >= PhotoTriage::MIN_CONFIDENCE;

        return match (true) {
            $confident && $reading->category === AIAttachmentReading::USAGE_QUESTION && $reading->knowledge_topic !== null => sprintf(
                'Based on the guest\'s photo (%s) and the knowledge entry "%s".',
                $subject,
                $reading->knowledge_topic,
            ),
            $confident && $reading->category === AIAttachmentReading::USAGE_QUESTION => sprintf(
                'Based on the guest\'s photo (%s). The knowledge base has no how-to for it, so these replies give no instructions.',
                $subject,
            ),
            $confident && in_array($reading->category, PhotoTriage::ESCALATE, true) => sprintf(
                'Based on the guest\'s photo, which appears to show %s. Handed to the team.',
                $subject,
            ),
            default => sprintf('Based on the guest\'s photo (%s).', $subject),
        };
    }

    /**
     * When the file arrived: its message's time, or the upload's while it
     * waits in the composer.
     */
    public function arrivedAt(MessageAttachment $row): ?CarbonImmutable
    {
        if ($row->message_id === null) {
            return $row->created_at === null ? null : CarbonImmutable::instance($row->created_at);
        }

        $message = $row->relationLoaded('message') ? $row->message : $row->message()->first();
        $at = $message?->sent_at ?? $message?->created_at;

        return $at === null ? null : CarbonImmutable::instance($at);
    }

    /**
     * The provider that reads for this conversation's property: the
     * property's own choice, or the account's when that one cannot see.
     */
    private function providerFor(Conversation $conversation): AIProviderInterface
    {
        $property = $conversation->property ?? $conversation->reservation?->property;
        $provider = $property !== null ? $this->providers->forProperty($property) : $this->providers->default();

        if (! $provider instanceof ReadsAttachments) {
            $fallback = $this->providers->default();

            if ($fallback instanceof ReadsAttachments) {
                return $fallback;
            }
        }

        return $provider;
    }

    /**
     * Ask the provider about the file. Its bytes are fetched only for one
     * that can see and is live: nothing is read from the channel to be told
     * that no model is configured.
     */
    private function ask(AIProviderInterface $provider, MessageAttachment $row): AIAttachmentReading
    {
        $from = $this->originOf($row) === AttachmentReading::ORIGIN_GUEST ? AIAttachment::ORIGIN_GUEST : AIAttachment::ORIGIN_STAFF;
        $name = $row->name ?? ($row->kind === MessageAttachment::KIND_IMAGE ? 'photo' : 'attachment');

        if (! $provider instanceof ReadsAttachments) {
            return AIAttachmentReading::notRead(
                $provider->key(),
                'The AI answering for this property cannot look at photos or files, so this one was not read.',
            );
        }

        if (! $provider->isLive()) {
            return $provider->readAttachment(new AIAttachment(
                id: (string) $row->getKey(),
                origin: $from,
                filename: $name,
                mediaType: $row->mime_type,
            ));
        }

        if ($row->size_bytes !== null && $row->size_bytes > AttachmentTypes::MAX_FETCH_BYTES) {
            return AIAttachmentReading::notRead($provider->key(), 'This file is too large to read here.');
        }

        $conversation = $row->conversation;
        [$stored, $contents] = $this->attachments->open($conversation, AttachmentEntry::fromRow($row));
        $bytes = $contents ?? (string) AttachmentStorage::disk()->get((string) $stored->path);

        $property = $conversation->property ?? $conversation->reservation?->property;
        $words = $row->message === null ? null : AttachmentLines::split((string) $row->message->body)['text'];

        return $provider->readAttachment(
            new AIAttachment(
                id: (string) $row->getKey(),
                origin: $from,
                filename: $stored->name ?? $name,
                mediaType: $stored->mime_type,
                bytes: $bytes,
            ),
            [
                'property' => $property?->display_name ?? $property?->name,
                'message' => $words,
                'from' => $from === AIAttachment::ORIGIN_GUEST ? 'the guest' : 'the host\'s team',
            ],
        );
    }

    /**
     * Take the reading row for this file, creating it if need be. Null when
     * it is not this worker's to fill: read already (unless a person asked),
     * or somebody else is on it.
     */
    private function claim(MessageAttachment $row, bool $manual): ?AttachmentReading
    {
        $reading = AttachmentReading::query()->where('message_attachment_id', $row->getKey())->first()
            ?? $this->create($row);

        if ($reading->status !== AttachmentReading::STATUS_PENDING && ! $manual) {
            return null;
        }

        if ($reading->status !== AttachmentReading::STATUS_PENDING) {
            // Asked for by a person after it was read: read again.
            $reading->forceFill(['status' => AttachmentReading::STATUS_PENDING, 'started_at' => null])->save();
        }

        $taken = AttachmentReading::query()
            ->whereKey($reading->getKey())
            ->where('status', AttachmentReading::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('started_at')
                ->orWhere('started_at', '<', now()->subMinutes(self::STALE_MINUTES)->toIso8601String()))
            ->update(['started_at' => now()->toIso8601String(), 'attempts' => DB::raw('attempts + 1')]);

        return $taken === 1 ? $reading->refresh() : null;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function create(MessageAttachment $row, array $extra = []): AttachmentReading
    {
        try {
            // Its own transaction, so a lost race is a savepoint rolled back
            // rather than a caller's transaction left unusable.
            return DB::transaction(fn (): AttachmentReading => AttachmentReading::query()->create([
                'organization_id' => $row->organization_id,
                'message_attachment_id' => $row->getKey(),
                'conversation_id' => $row->conversation_id,
                'message_id' => $row->message_id,
                'origin' => $this->originOf($row),
                'status' => AttachmentReading::STATUS_PENDING,
                ...$extra,
            ]));
        } catch (UniqueConstraintViolationException) {
            return AttachmentReading::query()->where('message_attachment_id', $row->getKey())->firstOrFail();
        }
    }

    private function fail(AttachmentReading $reading, string $reason, AIProviderInterface $provider): AttachmentReading
    {
        $reading->forceFill([
            'status' => AttachmentReading::STATUS_FAILED,
            'provider' => $provider->key(),
            'error' => $reason,
            'read_at' => now(),
        ])->save();

        return $reading;
    }

    /** A guest's file, or one the team sent (from here or on the channel). */
    private function originOf(MessageAttachment $row): string
    {
        if ($row->source === MessageAttachment::SOURCE_UPLOAD) {
            return AttachmentReading::ORIGIN_STAFF;
        }

        $message = $row->relationLoaded('message') ? $row->message : $row->message()->first();

        return $message !== null && $message->direction === Message::INBOUND
            ? AttachmentReading::ORIGIN_GUEST
            : AttachmentReading::ORIGIN_STAFF;
    }
}
