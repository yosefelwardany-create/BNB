<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Str;

/**
 * A conversation the agent has handed to a person.
 *
 * The agent holds a reply it is unsure of, or one it was told to leave to a
 * person, and fails one it could not deliver. Either way a guest is waiting
 * on somebody, and until now the only trace was a note inside the thread and
 * a bell notification that scrolls away. The flag puts it on the
 * conversation, where the inbox can filter and count it.
 *
 * It is a record of what happened, never a gate: nothing here changes what
 * the agent sends or holds.
 */
class Handoffs
{
    public function flag(Conversation $conversation, string $reason): void
    {
        $conversation->forceFill([
            'needs_human_at' => $conversation->needs_human_at ?? now(),
            'needs_human_reason' => Str::limit(trim($reason), 490),
        ])->save();
    }

    public function clear(Conversation $conversation): Conversation
    {
        if ($conversation->needs_human_at !== null) {
            $conversation->forceFill(['needs_human_at' => null, 'needs_human_reason' => null])->save();
        }

        return $conversation;
    }

    /**
     * Whether a reply takes the conversation off a person's desk: one a
     * person wrote, here or on the channel, after it was handed over. The
     * agent's own replies and automations do not.
     */
    public function answeredBy(Conversation $conversation, Message $message): bool
    {
        if ($conversation->needs_human_at === null || $message->direction !== Message::OUTBOUND
            || in_array($message->author_type, ['ai', 'system'], true) || $message->automation_rule_id !== null) {
            return false;
        }

        $at = $message->sent_at ?? $message->created_at ?? now();

        return $at->greaterThanOrEqualTo($conversation->needs_human_at);
    }
}
