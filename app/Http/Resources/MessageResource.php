<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Agents\Support\HeldDraft;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentLines;
use App\Domain\Messaging\Support\Languages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array{kind: string, label: string}
     */
    private function sender(): array
    {
        $message = $this->resource;

        if ($message->direction === Message::INBOUND) {
            return $message->author_type === 'owner'
                ? ['kind' => 'owner', 'label' => $message->author_name ?: 'Owner']
                : ['kind' => 'guest', 'label' => $message->author_name ?: 'Guest'];
        }

        if ($message->author_type === 'ai' || isset($message->metadata['automatic_reply_to'])) {
            return ['kind' => 'bot', 'label' => $message->author_name ?: 'Agent'];
        }

        if ($message->automation_rule_id !== null || $message->author_type === 'system') {
            return ['kind' => 'bot', 'label' => $message->author_name ?: 'Automation'];
        }

        // A note nobody signed in wrote: the agent's own, beside a reply it
        // held or could not send.
        if ($message->is_internal_note && $message->user_id === null) {
            return ['kind' => 'bot', 'label' => 'Agent'];
        }

        $person = $message->relationLoaded('user') ? $message->user?->name : null;

        return ['kind' => 'staff', 'label' => $message->author_name ?: ($person ?: 'Staff')];
    }

    /**
     * @return array<string, mixed>
     */
    private function translation(): array
    {
        $stored = $this->metadata['translation'];
        $status = in_array($stored['status'] ?? null, ['translated', 'same_language', 'failed'], true) ? $stored['status'] : 'failed';
        $source = is_string($stored['source_language'] ?? null) ? $stored['source_language'] : null;

        return [
            'status' => $status,
            'source_language' => $source,
            'source_language_name' => Languages::name($source, $stored['source_language_name'] ?? null),
            'target_language' => $stored['target_language'] ?? null,
            'text' => $status === 'translated' ? (string) ($stored['text'] ?? '') : null,
            'translated_at' => $stored['translated_at'] ?? $stored['failed_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sentTranslation(): array
    {
        $stored = $this->metadata['sent_translation'];

        return [
            'original' => (string) ($stored['original'] ?? ''),
            'source_language' => $stored['source_language'] ?? null,
            'source_language_name' => Languages::name($stored['source_language'] ?? null),
            'target_language' => $stored['target_language'] ?? null,
            'target_language_name' => Languages::name($stored['target_language'] ?? null),
            'edited' => (bool) ($stored['edited'] ?? false),
        ];
    }

    public function toArray(Request $request): array
    {
        $delivery = $this->metadata['delivery'] ?? null;
        $draft = HeldDraft::of($this->resource);

        /*
         * The words, and the photos and files as files. A Channex message
         * stores a line per file after the guest's words; those lines are
         * left out here (and only those, at the very end, so a position into
         * the words is still right) and listed as attachments instead.
         * Nothing stored changes.
         */
        $words = AttachmentLines::appliesTo($this->channel, (bool) $this->is_internal_note)
            ? AttachmentLines::split((string) $this->body)['text']
            : $this->body;
        $files = array_map(
            fn (AttachmentEntry $entry): array => $entry->toArray((string) $this->conversation_id),
            app(MessageAttachments::class)->entries($this->resource),
        );

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'direction' => $this->direction,
            'transport' => $this->transport,
            'channel' => $this->channel,

            'subject' => $this->subject,
            'body' => $words,
            'body_html' => $this->body_html,
            'preview' => $this->preview(),

            'author_type' => $this->author_type,
            'author_name' => $this->author_name,
            'user_id' => $this->user_id,
            'author' => new UserResource($this->whenLoaded('user')),
            'is_internal_note' => (bool) $this->is_internal_note,

            // Who wrote it, in the three words staff asked for: the guest,
            // a person on the team, or the bot (a Habitat agent or an
            // automation). Decided here so every screen says it the same way.
            'sender' => $this->sender(),

            /*
             * What the agent did about this message, if anything.
             *
             * Only the status and the reason, which is all a screen needs and
             * the only part a person can act on. It is here so the thread can
             * say "held — the agent could not share some details" under the
             * message it refers to; until now that lived in an internal note,
             * which reads as a reply rather than as a decision about one, and
             * in metadata nothing displayed.
             */
            'automatic_reply' => $this->when(
                isset($this->metadata['automatic_reply']),
                fn (): array => [
                    'status' => $this->metadata['automatic_reply']['status'] ?? null,
                    'detail' => $this->metadata['automatic_reply']['detail'] ?? null,
                ],
            ),

            /*
             * The reply the agent held for review, on the note that keeps it:
             * the words, why it held them, and whether somebody has since sent
             * or discarded it. Only on such a note. Read from the note's words
             * when it was written before drafts were recorded as data.
             */
            'held_draft' => $this->when($draft !== null, fn (): ?array => $draft?->toArray()),

            // Provenance. A manager must always be able to tell what a person
            // wrote, what a template produced and what a model drafted.
            'is_ai_generated' => (bool) $this->is_ai_generated,
            'template_id' => $this->template_id,
            'automation_rule_id' => $this->automation_rule_id,

            'status' => $this->status,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
            'failure_reason' => $this->failure_reason,

            // Whether anything actually left the building. A message recorded
            // by a local transport is marked so here and shown as such, never
            // presented to an operator as delivered.
            'delivery' => $delivery === null ? null : [
                'transport' => $delivery['transport'] ?? null,
                'simulated' => (bool) ($delivery['simulated'] ?? false),
                'reason' => $delivery['reason'] ?? null,
                'fallback_from' => $delivery['fallback_from'] ?? null,
            ],

            /*
             * A guest's message in the account's language, beside — never in
             * place of — what they wrote. `translated` carries the text;
             * `same_language` says there was nothing to translate; `failed`
             * says the inbox tried and could not, and shows the original.
             * The screen shows a translation only for the language it reads
             * in, which is `target_language` here and on the thread.
             */
            'translation' => $this->when(
                $this->direction === Message::INBOUND && is_array($this->metadata['translation'] ?? null),
                fn (): array => $this->translation(),
            ),

            // A reply sent in the guest's language: the words the person
            // wrote before it was translated, kept so anybody reading the
            // thread later can see what was meant as well as what went.
            'sent_translation' => $this->when(
                $this->direction === Message::OUTBOUND && is_array($this->metadata['sent_translation'] ?? null),
                fn (): array => $this->sentTranslation(),
            ),

            // An approved WhatsApp template, by name and language, so the
            // thread can say so. Nothing else of the metadata is shown.
            'metadata' => $this->when(
                is_array($this->metadata['whatsapp_template'] ?? null),
                fn (): array => ['whatsapp_template' => [
                    'name' => (string) ($this->metadata['whatsapp_template']['name'] ?? ''),
                    'language' => (string) ($this->metadata['whatsapp_template']['language'] ?? ''),
                ]],
            ),

            'language' => $this->language,
            // Each with an address under the API, read with the person's
            // own token; never the channel's link or a storage address.
            'attachments' => $files,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
