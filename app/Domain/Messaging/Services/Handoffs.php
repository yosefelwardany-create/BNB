<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Agents\Services\ReplySuggestions;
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
 * It is a record of what happened, never a gate by itself: what it does to
 * the agent's next reply is {@see ConversationPause}'s to say.
 */
class Handoffs
{
    /**
     * @param  Message|null  $about  the guest message that was not answered,
     *                               when the caller knows it; otherwise the
     *                               conversation's latest
     * @param  string  $trigger  held, failed or handed_off
     */
    public function flag(Conversation $conversation, string $reason, ?Message $about = null, string $trigger = ReplySuggestion::TRIGGER_HANDED_OFF): void
    {
        $conversation->forceFill([
            'needs_human_at' => $conversation->needs_human_at ?? now(),
            'needs_human_reason' => Str::limit(trim($reason), 490),
        ]);

        // A hand-off made after a person let the agent answer this guest
        // again is a new one, and pauses the agent for the guest again.
        app(ConversationPause::class)->forgetLiftedHandoff($conversation);
        $conversation->save();

        // Whoever picks it up gets three replies to start from, prepared in
        // the background. Queuing them changes nothing the agent sends: they
        // reach the guest only if a person clicks one.
        app(ReplySuggestions::class)->queue($conversation, $about, $trigger);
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
