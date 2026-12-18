<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What a person does with a reply the agent held: send it, or put it away.
 *
 * Sending is not done here. The conversation's own send endpoint sends the
 * draft, exactly as it sends a typed reply, and this class only brackets it:
 * a claim before, so two clicks cannot both send; the provenance the message
 * is written with; and afterwards, what the draft became.
 *
 * The claim is a row lock and a state written under it, committed before the
 * send starts. Not one transaction around the send, because delivery happens
 * after the send's own commit on purpose — a slow channel must not hold a
 * lock open, and a refused send must not roll back the record that it was
 * tried. A claim left behind by a process that died mid-send is taken over
 * after ten minutes, but only when no message was written for it: if one
 * was, the draft went and stays went.
 *
 * Nothing here deletes. A discarded draft stays on the thread, marked. So
 * does one put away because a reply went to the guest after it ({@see supersede()}).
 */
final class HeldDrafts
{
    private const ABANDONED_AFTER_MINUTES = 10;

    /**
     * Take the draft for sending, or say why it cannot be.
     *
     * @throws ValidationException when the note is not a held draft on this conversation
     */
    public function claim(Conversation $conversation, string $noteId, User $by): HeldDraft
    {
        return DB::transaction(function () use ($conversation, $noteId, $by): HeldDraft {
            $note = $this->lockedNote($conversation, $noteId);
            $draft = $note === null ? null : HeldDraft::of($note);

            if ($draft === null) {
                throw ValidationException::withMessages([
                    'held_draft_id' => 'That is not a draft the agent held on this conversation.',
                ]);
            }

            $this->refuseUnlessPending($draft, 'This draft was discarded, so it cannot be sent.');

            return $this->write($note, [
                ...$this->recorded($draft),
                'state' => HeldDraft::SENDING,
                'claim' => (string) Str::ulid(),
                'claimed_by_id' => $by->getKey(),
                'claimed_at' => CarbonImmutable::now()->toIso8601String(),
            ]);
        });
    }

    /**
     * What the reply is written with, besides its words: that a model wrote
     * the draft, that this person approved it, which draft, and whether they
     * changed it.
     *
     * @return array<string, mixed>
     */
    public function provenance(HeldDraft $draft, string $body, User $by): array
    {
        return [
            'is_ai_generated' => true,
            'ai_provider' => $draft->provider() ?? 'agent',
            'approved_by_id' => $by->getKey(),
            'metadata' => [
                'held_draft_id' => $draft->note->getKey(),
                'edited' => $draft->editedBy($body),
            ],
        ];
    }

    /**
     * After the send: sent, or back to waiting with why.
     *
     * A reply the channel refused is on the thread marked failed, as any
     * refused reply is; the draft is not spent by it and can be sent again.
     */
    public function settle(HeldDraft $claimed, Message $sent, User $by): HeldDraft
    {
        return DB::transaction(function () use ($claimed, $sent, $by): HeldDraft {
            [$note, $stored] = $this->ownClaim($claimed);

            if ($note === null) {
                return $claimed;
            }

            if ($sent->hasFailed()) {
                return $this->write($note, [...$stored, 'last_failure' => [
                    'message_id' => $sent->getKey(),
                    'reason' => $sent->failure_reason ?? 'The channel did not take the message.',
                    'at' => CarbonImmutable::now()->toIso8601String(),
                ]]);
            }

            unset($stored['last_failure']);

            return $this->write($note, [
                ...$stored,
                'state' => HeldDraft::SENT,
                'sent_message_id' => $sent->getKey(),
                'sent_by_id' => $by->getKey(),
                'sent_by_name' => $by->name,
                'sent_at' => CarbonImmutable::now()->toIso8601String(),
                'edited' => (bool) ($sent->metadata['edited'] ?? false),
                'delivery_simulated' => (bool) ($sent->metadata['delivery']['simulated'] ?? false),
            ]);
        });
    }

    /**
     * The send stopped before it had an outcome: the draft waits again.
     */
    public function release(HeldDraft $claimed, Throwable $exception): void
    {
        DB::transaction(function () use ($claimed, $exception): void {
            [$note, $stored] = $this->ownClaim($claimed);

            if ($note !== null) {
                $this->write($note, [...$stored, 'last_failure' => [
                    'message_id' => null,
                    'reason' => sprintf('The send stopped before it finished (%s).', class_basename($exception)),
                    'at' => CarbonImmutable::now()->toIso8601String(),
                ]]);
            }
        });
    }

    /**
     * Put the draft away. The note stays on the thread, marked with who and
     * when; doing it twice is the same as once.
     */
    public function discard(Conversation $conversation, string $noteId, User $by): Message
    {
        return DB::transaction(function () use ($conversation, $noteId, $by): Message {
            $note = $this->lockedNote($conversation, $noteId);
            $draft = $note === null ? null : HeldDraft::of($note);

            abort_if($draft === null, 404, 'That is not a draft the agent held on this conversation.');

            // Already put away, by a person or by a later reply.
            if (in_array($draft->state(), [HeldDraft::DISCARDED, HeldDraft::SUPERSEDED], true)) {
                return $note;
            }

            $this->refuseUnlessPending($draft, 'This draft was already discarded.');

            return $this->write($note, [
                ...$this->recorded($draft),
                'state' => HeldDraft::DISCARDED,
                'discarded_by_id' => $by->getKey(),
                'discarded_by_name' => $by->name,
                'discarded_at' => CarbonImmutable::now()->toIso8601String(),
            ])->note;
        });
    }

    /**
     * Put the draft out of the way for good: it stops taking room on the
     * thread for everybody who reads it.
     *
     * A draft still waiting is discarded with it, in the same lock, because a
     * draft nobody can see must not be sent by somebody who saw it a moment
     * ago. A draft already sent or discarded is only folded away; what was
     * sent stays on the thread as its own message. The note itself is kept,
     * marked with who dismissed it and when, so nothing is lost from the
     * record; doing it twice is the same as once.
     */
    public function dismiss(Conversation $conversation, string $noteId, User $by): Message
    {
        return DB::transaction(function () use ($conversation, $noteId, $by): Message {
            $note = $this->lockedNote($conversation, $noteId);
            $draft = $note === null ? null : HeldDraft::of($note);

            abort_if($draft === null, 404, 'That is not a draft the agent held on this conversation.');

            if ($draft->dismissed()) {
                return $note;
            }

            $now = CarbonImmutable::now()->toIso8601String();
            $stored = $this->recorded($draft);

            if (! in_array($draft->state(), [HeldDraft::SENT, HeldDraft::DISCARDED, HeldDraft::SUPERSEDED], true)) {
                $this->refuseUnlessPending($draft, 'This draft was already discarded.');

                $stored = [
                    ...$stored,
                    'state' => HeldDraft::DISCARDED,
                    'discarded_by_id' => $by->getKey(),
                    'discarded_by_name' => $by->name,
                    'discarded_at' => $now,
                ];
                unset($stored['claim'], $stored['claimed_by_id'], $stored['claimed_at']);
            }

            return $this->write($note, [
                ...$stored,
                'dismissed_by_id' => $by->getKey(),
                'dismissed_by_name' => $by->name,
                'dismissed_at' => $now,
            ])->note;
        });
    }

    /**
     * Put a waiting draft away because a reply went to the guest after it
     * ({@see SupersededDrafts}). The note stays, marked with that reply and
     * when. A draft being sent, sent or put away already is left as it is.
     *
     * @return bool whether this draft was put away now
     */
    public function supersede(string $noteId, Message $reply): bool
    {
        return DB::transaction(function () use ($noteId, $reply): bool {
            $note = Message::query()
                ->forOrganization($reply->organization_id)
                ->where('conversation_id', $reply->conversation_id)
                ->where('is_internal_note', true)
                ->whereKey($noteId)
                ->lockForUpdate()
                ->first();
            $draft = $note === null ? null : HeldDraft::of($note);

            if ($draft === null || $draft->state() !== HeldDraft::PENDING) {
                return false;
            }

            $this->write($note, [
                ...$this->recorded($draft),
                'state' => HeldDraft::SUPERSEDED,
                'superseded_by_message_id' => $reply->getKey(),
                'superseded_at' => CarbonImmutable::now()->toIso8601String(),
            ]);

            return true;
        });
    }

    private function lockedNote(Conversation $conversation, string $noteId): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('is_internal_note', true)
            ->whereKey($noteId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Sent, being sent, or discarded: each said in a sentence a person can act on.
     */
    private function refuseUnlessPending(HeldDraft $draft, string $discarded): void
    {
        $state = $draft->state();

        if ($state === HeldDraft::SENDING && $this->abandoned($draft)) {
            return;
        }

        match ($state) {
            HeldDraft::SENT => abort(409, 'This draft has already been sent.'),
            HeldDraft::DISCARDED => abort(409, $discarded),
            HeldDraft::SUPERSEDED => abort(409, 'A reply went to the guest after this draft, so it was put away.'),
            HeldDraft::SENDING => abort(409, $this->replyFor($draft) !== null
                ? 'This draft has already been sent.'
                : 'Somebody is sending this draft right now.'),
            default => null,
        };
    }

    /**
     * A claim nobody finished: old, and no reply was ever written for it.
     */
    private function abandoned(HeldDraft $draft): bool
    {
        $at = $draft->stored['claimed_at'] ?? null;

        if (! is_string($at)) {
            return $this->replyFor($draft) === null;
        }

        return CarbonImmutable::parse($at)->addMinutes(self::ABANDONED_AFTER_MINUTES)->isPast()
            && $this->replyFor($draft) === null;
    }

    private function replyFor(HeldDraft $draft): ?string
    {
        return Message::query()
            ->where('conversation_id', $draft->note->conversation_id)
            ->where('metadata->held_draft_id', $draft->note->getKey())
            ->value('id');
    }

    /**
     * The note again, locked, if this claim still holds it; and what it
     * stored, without the claim.
     *
     * @return array{0: Message|null, 1: array<string, mixed>}
     */
    private function ownClaim(HeldDraft $claimed): array
    {
        $note = Message::query()->whereKey($claimed->note->getKey())->lockForUpdate()->first();
        $current = $note === null ? null : HeldDraft::of($note);

        if ($current === null || $current->state() !== HeldDraft::SENDING
            || ($current->stored['claim'] ?? null) !== ($claimed->stored['claim'] ?? null)) {
            return [null, []];
        }

        $stored = $current->stored;
        unset($stored['state'], $stored['claim'], $stored['claimed_by_id'], $stored['claimed_at']);

        return [$note, $stored];
    }

    /**
     * Everything the draft is, written down: what the note already stored,
     * and for a note written before drafts were recorded, the words and the
     * question read from the thread.
     *
     * @return array<string, mixed>
     */
    private function recorded(HeldDraft $draft): array
    {
        return [
            ...$draft->stored,
            'reply' => $draft->reply,
            'reason' => $draft->reason,
            'for_message_id' => $draft->forMessageId() ?? $this->question($draft->note),
        ];
    }

    /**
     * The guest message a note from before drafts were recorded answered:
     * the latest from the guest at or before it.
     */
    private function question(Message $note): ?string
    {
        return Message::query()
            ->where('conversation_id', $note->conversation_id)
            ->where('direction', Message::INBOUND)
            ->where('created_at', '<=', $note->created_at ?? CarbonImmutable::now())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('id');
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function write(Message $note, array $stored): HeldDraft
    {
        $note->forceFill(['metadata' => [...($note->metadata ?? []), 'held_draft' => $stored]])->save();

        return HeldDraft::of($note) ?? throw new \LogicException('A held draft stopped being one while it was written.');
    }
}
