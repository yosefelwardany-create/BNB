<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Agents\Services\AgentGates;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Str;

/**
 * Which guest message a conversation was handed to a person over, and what
 * in it to mark.
 *
 * Worked out when the thread is read, from what is already on it: the agent
 * writes its decision onto the guest message it was answering (held or
 * failed, with the reason), and the same reason onto the conversation when
 * it hands it over. The message whose reason is the conversation's is the
 * one. Nothing is stored, so it can never disagree with the hand-off it
 * explains, and threads handed over before this existed are explained too.
 *
 *  - A subject the property always hands over ("anything mentioning
 *    'neighbour'"): those words, marked like a topic's.
 *  - The agent unsure (could not tell what was asked, or below the
 *    property's confidence floor): the whole message, lightly, because no one
 *    word made it unsure.
 *  - Held or failed for any other reason: the whole message, lightly, so the
 *    one waiting can be found; the reason says why.
 *  - A hand-over not about one message (a room nobody could work out): none.
 *
 * The sentences are the agent's gates' own ({@see AgentGates::reasonToHold()}),
 * read back here; the tests hold the two together.
 */
final class HandoffEvidence
{
    /** Kept in step with Handoffs::flag(), which stores the reason this way. */
    private const REASON_LIMIT = 490;

    private const ESCALATED = '/^This property escalates anything mentioning "(.+)"\.$/su';

    private const UNSURE = [
        '/^The agent could not tell what this question was about\b/u',
        '/^The agent was \d+% sure, below\b/u',
    ];

    /**
     * @param  iterable<Message>  $messages  the thread's messages, oldest first
     * @return array{message_id: string, start: int|null, length: int|null, text: string|null, kind: 'words'|'unsure'|'held'|'failed'}|null
     */
    public static function of(Conversation $conversation, iterable $messages): ?array
    {
        $reason = trim((string) $conversation->needs_human_reason);

        if ($conversation->needs_human_at === null || $reason === '') {
            return null;
        }

        $message = self::cause($reason, $messages);

        if ($message === null) {
            return null;
        }

        $body = (string) $message->body;
        $whole = [
            'message_id' => (string) $message->getKey(),
            'start' => null,
            'length' => null,
            'text' => null,
        ];

        if (preg_match(self::ESCALATED, $reason, $match) === 1) {
            $start = mb_stripos($body, $match[1]);
            $length = mb_strlen($match[1]);
            $text = $start === false ? null : mb_substr($body, $start, $length);

            if ($text !== null && mb_strtolower($text) === mb_strtolower($match[1])) {
                return array_merge($whole, ['start' => $start, 'length' => $length, 'text' => $text, 'kind' => 'words']);
            }
        }

        foreach (self::UNSURE as $pattern) {
            if (preg_match($pattern, $reason) === 1) {
                return $whole + ['kind' => 'unsure'];
            }
        }

        return $whole + [
            'kind' => ($message->metadata['automatic_reply']['status'] ?? null) === 'failed' ? 'failed' : 'held',
        ];
    }

    /**
     * The newest guest message the agent held or failed for the reason the
     * conversation was handed over.
     *
     * @param  iterable<Message>  $messages
     */
    private static function cause(string $reason, iterable $messages): ?Message
    {
        $found = null;

        foreach ($messages as $message) {
            $attempt = $message->metadata['automatic_reply'] ?? null;

            if ($message->direction !== Message::INBOUND || $message->is_internal_note || ! is_array($attempt)
                || ! in_array($attempt['status'] ?? null, ['held', 'failed'], true)) {
                continue;
            }

            if (Str::limit(trim((string) ($attempt['detail'] ?? '')), self::REASON_LIMIT) === $reason) {
                $found = $message;
            }
        }

        return $found;
    }
}
