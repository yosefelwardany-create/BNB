<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\WhatsApp\Exceptions\WhatsAppWindowClosed;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Domain\WhatsApp\Support\WhatsAppPhone;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * WhatsApp's 24-hour customer service window.
 *
 * Free text may go to a customer only until 24 hours after their latest
 * message; after that only an approved template may. The time is kept on the
 * conversation (`metadata.whatsapp.last_customer_message_at`) as each of the
 * customer's messages arrives, so a list of threads reads it without a query
 * per row. A reaction does not count: it is not a message to answer.
 *
 * Checked on the server for every way free text leaves: a person's reply, a
 * held draft or a suggestion sent from the thread, the agent's automatic
 * reply and a scheduled message. A template is never refused.
 */
class WhatsAppWindow
{
    /** When the customer last wrote, or null before they have. */
    public function lastCustomerMessageAt(Conversation $conversation): ?CarbonImmutable
    {
        $whatsapp = $conversation->metadata[WhatsApp::METADATA] ?? null;

        // A thread the webhook opened keeps the time itself; only one made
        // some other way falls back to its latest inbound message.
        if (! is_array($whatsapp)) {
            return $conversation->last_inbound_at === null ? null : CarbonImmutable::instance($conversation->last_inbound_at);
        }

        $stored = $whatsapp['last_customer_message_at'] ?? null;

        try {
            return is_string($stored) && $stored !== '' ? CarbonImmutable::parse($stored) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function closesAt(Conversation $conversation): ?CarbonImmutable
    {
        return $this->lastCustomerMessageAt($conversation)?->addHours(WhatsApp::WINDOW_HOURS);
    }

    /** Whether free text may go at the moment given (now by default). */
    public function isOpen(Conversation $conversation, ?DateTimeInterface $at = null): bool
    {
        $closes = $this->closesAt($conversation);

        return $closes !== null && CarbonImmutable::instance($at ?? CarbonImmutable::now())->lessThan($closes);
    }

    /**
     * The conversation's `whatsapp` block, or null for any other channel.
     *
     * @return array{phone: string, profile_name: string|null, window_open: bool, window_closes_at: string|null}|null
     */
    public function state(Conversation $conversation): ?array
    {
        if ($conversation->channel !== WhatsApp::CHANNEL) {
            return null;
        }

        $stored = $conversation->metadata[WhatsApp::METADATA] ?? [];
        $name = $stored['profile_name'] ?? null;

        return [
            'phone' => WhatsAppPhone::e164($stored['phone'] ?? $conversation->external_thread_id) ?? (string) $conversation->external_thread_id,
            'profile_name' => is_string($name) && trim($name) !== '' ? $name : null,
            'window_open' => $this->isOpen($conversation),
            'window_closes_at' => $this->closesAt($conversation)?->toIso8601String(),
        ];
    }

    /**
     * Refuse free text on a WhatsApp conversation whose window is closed.
     * Nothing for any other conversation.
     *
     * @throws WhatsAppWindowClosed
     */
    public function assertOpen(Conversation $conversation): void
    {
        if ($conversation->channel === WhatsApp::CHANNEL && ! $this->isOpen($conversation)) {
            throw WhatsAppWindowClosed::make();
        }
    }

    /**
     * Why the agent's reply is held rather than sent, when it is because the
     * window is closed. Null when the window does not stop it.
     */
    public function holdReason(Conversation $conversation): ?string
    {
        return $conversation->channel === WhatsApp::CHANNEL && ! $this->isOpen($conversation)
            ? 'The 24-hour WhatsApp window is closed, so this reply cannot be sent as written. Send an approved template instead.'
            : null;
    }

    /** Why a scheduled message was not sent, when it is the window. */
    public function scheduledRefusal(?Conversation $conversation): ?string
    {
        return $conversation !== null && $conversation->channel === WhatsApp::CHANNEL && ! $this->isOpen($conversation)
            ? 'Not sent: the 24-hour WhatsApp window had closed. Send an approved template instead.'
            : null;
    }
}
