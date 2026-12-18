<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Operations\Models\Task;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Str;

/**
 * Where a change came from, with the link that opens it in the app.
 *
 * The links are the ones the app already uses: a thread opens with
 * `/inbox?conversation=`, a booking is found with `/reservations?search=` and
 * its confirmation code, and a card opens on the board with
 * `/operations?card=`.
 */
final class CardSource
{
    public const MESSAGE = 'message';

    public const CONVERSATION = 'conversation';

    public const RESERVATION = 'reservation';

    public const TASK = 'task';

    public function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly string $label,
        public readonly string $url,
    ) {}

    /** A guest's message; the link opens its conversation. */
    public static function message(Message $message, ?string $who = null): self
    {
        $quote = Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $message->body)), 60);

        return new self(
            self::MESSAGE,
            $message->getKey(),
            sprintf('%s: "%s"', $who ?? 'Guest message', $quote),
            self::conversationUrl($message->conversation_id),
        );
    }

    public static function conversation(Conversation $conversation, ?string $who = null): self
    {
        return new self(
            self::CONVERSATION,
            $conversation->getKey(),
            $who === null ? 'Guest conversation' : 'Conversation with '.$who,
            self::conversationUrl($conversation->getKey()),
        );
    }

    public static function reservation(Reservation $reservation): self
    {
        return new self(
            self::RESERVATION,
            $reservation->getKey(),
            'Booking '.$reservation->confirmation_code,
            self::reservationUrl((string) $reservation->confirmation_code),
        );
    }

    public static function task(Task $task): self
    {
        return new self(
            self::TASK,
            $task->getKey(),
            trim(sprintf('%s %s', $task->reference, Str::limit((string) $task->title, 60))),
            self::cardUrl($task->getKey()),
        );
    }

    /**
     * @param  array<string, mixed>|null  $stored
     */
    public static function fromArray(?array $stored): ?self
    {
        if (! is_array($stored) || ! isset($stored['type'], $stored['id'])) {
            return null;
        }

        return new self(
            (string) $stored['type'],
            (string) $stored['id'],
            (string) ($stored['label'] ?? ''),
            (string) ($stored['url'] ?? ''),
        );
    }

    public static function conversationUrl(string $conversationId): string
    {
        return '/inbox?conversation='.rawurlencode($conversationId);
    }

    public static function reservationUrl(string $confirmationCode): string
    {
        return '/reservations?search='.rawurlencode($confirmationCode);
    }

    public static function cardUrl(string $taskId): string
    {
        return '/operations?card='.rawurlencode($taskId);
    }

    /**
     * @return array{type: string, id: string, label: string, url: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'label' => $this->label, 'url' => $this->url];
    }
}
