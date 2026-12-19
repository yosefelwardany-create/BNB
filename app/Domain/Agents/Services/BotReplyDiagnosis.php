<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Channels\Services\ChannelMessageImporter;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Services\WhatsAppConnections;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Why the bot did, or did not, answer a conversation's latest guest message.
 *
 * Read-only. It walks the same gates {@see AutomaticGuestReplies::eligible()}
 * and the go-live guard apply, in the same order, and stops at the first that
 * says no, so a silence can be explained in one sentence ("The property's
 * agent is switched off") rather than by reading the code. It changes no
 * setting and decides nothing: the reply path is unchanged.
 */
class BotReplyDiagnosis
{
    public function __construct(private readonly ConversationPause $pauses) {}

    /**
     * What stopped the bot, with whether it is paused for this guest beside
     * it: a pause is said even when something else stopped it first, so the
     * person reading knows it would hold the next reply too.
     *
     * @return array{
     *     state: 'answered'|'answering'|'held'|'failed'|'blocked'|'waiting'|'nothing_to_answer',
     *     code: string,
     *     reason: string,
     *     message_id: ?string,
     *     message_at: ?string,
     *     pause: array<string, mixed>|null,
     * }
     */
    public function explain(Conversation $conversation): array
    {
        return $this->gates($conversation) + ['pause' => $this->pauses->state($conversation)];
    }

    /**
     * @return array{state: string, code: string, reason: string, message_id: ?string, message_at: ?string}
     */
    private function gates(Conversation $conversation): array
    {
        $conversation->loadMissing('property');
        $property = $conversation->property;

        if ($property === null) {
            return $this->blocked('no_property', 'This conversation is not on a property, so no property\'s bot can answer it.');
        }

        if ($conversation->participant_type !== 'guest') {
            return $this->blocked('not_guest', 'This is not a guest conversation; the bot only answers guests.');
        }

        if (isset($conversation->metadata[ChannelMessageImporter::NEEDS_ROOM])) {
            return $this->blocked('needs_room', 'Which room this conversation is about could not be worked out. Choose the room; the bot does not answer until then.');
        }

        $latest = $conversation->messages()->reorder()->where('is_internal_note', false)
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')->orderByDesc('id')->first();
        $guest = $conversation->messages()->reorder()->where('is_internal_note', false)
            ->where('direction', Message::INBOUND)->where('author_type', 'guest')
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')->orderByDesc('id')->first();

        if ($guest === null) {
            return $this->result('nothing_to_answer', 'no_guest_message', 'The guest has not written anything here yet.', null);
        }

        // What happened, when something did.
        $reply = $guest->metadata['automatic_reply'] ?? null;
        $status = is_array($reply) ? ($reply['status'] ?? null) : null;
        $detail = is_array($reply) && is_string($reply['detail'] ?? null) ? trim($reply['detail']) : '';

        if ($status === 'sent') {
            return $this->result('answered', 'answered', 'The bot answered the guest\'s latest message.', $guest);
        }

        if ($status === 'sending') {
            return $this->result('answering', 'answering', 'The bot is answering the guest\'s latest message now.', $guest);
        }

        if ($status === 'held') {
            return $this->result('held', 'held', 'The bot held its reply for a person'.($detail === '' ? '.' : ': '.$detail), $guest);
        }

        if ($status === 'failed') {
            return $this->result('failed', 'failed', 'The bot tried to answer and could not'.($detail === '' ? '.' : ': '.$detail), $guest);
        }

        if ($latest?->getKey() !== $guest->getKey()) {
            return $this->result('nothing_to_answer', 'answered_by_someone', 'The guest\'s latest message already has a reply after it.', $guest);
        }

        if ($conversation->status !== 'open') {
            return $this->blocked('not_open', sprintf('The conversation is %s; the bot only answers open conversations.', $conversation->status), $guest);
        }

        if (empty($conversation->external_thread_id)) {
            return $this->blocked('no_thread', 'This conversation has no channel thread to reply into.', $guest);
        }

        if ($guest->transport !== ($conversation->channel === WhatsApp::CHANNEL ? WhatsApp::TRANSPORT : 'channel') || ($guest->metadata['logged_by_hand'] ?? false)) {
            return $this->blocked('logged_by_hand', 'The guest\'s message was logged by hand here, not received from the channel.', $guest);
        }

        $brief = AgentBrief::fromSettings($property->settings);
        $settings = $property->settings['agent'] ?? [];
        $since = $settings['automatic_replies_since'] ?? null;

        if (! $brief->enabled) {
            return $this->blocked('agent_off', 'This property\'s agent is switched off.', $guest);
        }

        if (! $brief->automaticGuestReplies || ! is_string($since)) {
            return $this->blocked('auto_replies_off', 'Automatic replies are not switched on for this property.', $guest);
        }

        if ($brief->autoSend === []) {
            return $this->blocked('nothing_auto_send', 'No kind of answer is set to be sent automatically for this property.', $guest);
        }

        if (! in_array('send_message', $brief->mayDo, true)) {
            return $this->blocked('may_not_send', 'This property\'s agent is not allowed to send messages.', $guest);
        }

        $at = $guest->sent_at ?? $guest->created_at;

        if ($at !== null && $at->lessThan(GoLive::at())) {
            return $this->blocked('before_go_live', 'The guest wrote before Habitat started acting on messages; it is kept as history and not answered automatically.', $guest);
        }

        if ($at !== null && $at->lessThan(CarbonImmutable::parse($since))) {
            return $this->blocked('before_switched_on', 'The guest wrote before automatic replies were switched on for this property.', $guest);
        }

        $actor = User::find($settings['automatic_replies_authorized_by'] ?? null);
        $access = app(AccessControl::class);
        $access->flushMemo();

        if ($actor === null || ! $actor->isActive() || ! Gate::forUser($actor)->allows('update', $property)
            || ! $access->allows($actor, 'messages.send', $property->organization_id)) {
            return $this->blocked('authorizer', 'The person who switched automatic replies on can no longer send messages for this property; someone who can must switch them on again.', $guest);
        }

        $adapters = app(ChannelAdapterRegistry::class);

        try {
            // A WhatsApp thread is answered through the connected number.
            $whatsapp = app(WhatsAppConnections::class);
            $live = $conversation->channel === WhatsApp::CHANNEL
                ? $whatsapp->canSend($whatsapp->forConversation($conversation))
                : $adapters->has((string) $conversation->channel) && $adapters->make($conversation->channel)->isLive();
        } catch (Throwable) {
            $live = false;
        }

        if (! $live) {
            return $this->blocked('channel_not_live', 'This conversation\'s channel is not connected for sending.', $guest);
        }

        // Last, as the reply job reads it: after drafting, once every gate
        // above has let the reply through.
        $paused = $this->pauses->reasons($conversation);

        if ($paused !== []) {
            return $this->blocked('paused', sprintf(
                'The agent is paused for this guest — %s. It drafts a reply for a person to check and sends nothing until someone lets it answer again.',
                rtrim($paused[0]['text'], '.'),
            ), $guest);
        }

        return $this->result('waiting', 'waiting', 'Nothing stops the bot. It has not looked at this message yet; replies are picked up within a few minutes.', $guest);
    }

    /**
     * @return array{state: string, code: string, reason: string, message_id: ?string, message_at: ?string}
     */
    private function blocked(string $code, string $reason, ?Message $message = null): array
    {
        return $this->result('blocked', $code, $reason, $message);
    }

    /**
     * @return array{state: string, code: string, reason: string, message_id: ?string, message_at: ?string}
     */
    private function result(string $state, string $code, string $reason, ?Message $message): array
    {
        return [
            'state' => $state,
            'code' => $code,
            'reason' => $reason,
            'message_id' => $message?->getKey(),
            'message_at' => ($message?->sent_at ?? $message?->created_at)?->toIso8601String(),
        ];
    }
}
