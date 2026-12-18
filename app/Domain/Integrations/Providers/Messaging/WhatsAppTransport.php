<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Providers\Messaging;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Integrations\Contracts\MessageTransportInterface;
use App\Domain\Integrations\DataObjects\DeliveryResult;
use App\Domain\Integrations\DataObjects\OutboundMessage;
use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use App\Domain\WhatsApp\Services\WhatsAppClient;
use App\Domain\WhatsApp\Services\WhatsAppConnections;
use App\Domain\WhatsApp\Services\WhatsAppWindow;
use App\Domain\WhatsApp\Support\WhatsApp;
use Illuminate\Support\Str;
use Throwable;

/**
 * Replying on WhatsApp, through Meta's Cloud API.
 *
 * Text goes as a text message; each photo or file from the composer is
 * uploaded to the number's media store and sent as its own message by its
 * media id; an approved template goes as a template message with its body
 * values. Meta answers with the message's id (`wamid`) and reports delivery
 * later through the webhook, so a message it took is `sent`, and becomes
 * `delivered`, `read` or `failed` as those reports arrive.
 *
 * The 24-hour window is enforced before anything reaches here
 * ({@see WhatsAppWindow}); Meta's own refusal
 * for it (131047) is answered in the same words.
 */
class WhatsAppTransport implements MessageTransportInterface
{
    /** WhatsApp's limit on one text message. */
    private const MAX_TEXT = 4096;

    /** Photos WhatsApp shows as photos, up to its 5 MB limit; anything else goes as a document. */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly WhatsAppConnections $connections,
    ) {}

    public function key(): string
    {
        return WhatsApp::TRANSPORT;
    }

    public function displayName(): string
    {
        return 'WhatsApp';
    }

    public function isLive(): bool
    {
        try {
            return $this->connections->canSend($this->connections->current());
        } catch (Throwable) {
            return false;
        }
    }

    public function simulationReason(): ?string
    {
        return $this->isLive() ? null : 'No WhatsApp Business number is connected, so nothing can be sent on WhatsApp.';
    }

    public function canDeliver(OutboundMessage $message): bool
    {
        return $this->undeliverableReason($message) === null;
    }

    public function undeliverableReason(OutboundMessage $message): ?string
    {
        if ($message->channel !== WhatsApp::CHANNEL || blank($message->externalThreadId)) {
            return 'This is not a WhatsApp conversation, so there is no WhatsApp number to send to.';
        }

        if (! $this->connections->canSend($this->account($message))) {
            return 'WhatsApp is not connected, so nothing was sent. Connect the number again in the WhatsApp Inbox.';
        }

        return null;
    }

    public function send(OutboundMessage $message): DeliveryResult
    {
        $refusal = $this->undeliverableReason($message);

        if ($refusal !== null) {
            return DeliveryResult::permanentFailure('whatsapp_unaddressable', $refusal);
        }

        /** @var ChannelAccount $account */
        $account = $this->account($message);
        $token = (string) $account->credential('access_token');
        $path = $account->external_account_id.'/messages';
        $to = (string) $message->externalThreadId;
        $template = $message->context['whatsapp_template'] ?? null;

        if (is_array($template)) {
            try {
                return DeliveryResult::accepted($this->messageId($this->client->post($token, $path, $this->templatePayload($to, $template))));
            } catch (WhatsAppRequestException $exception) {
                return $this->failure($account, $exception);
            }
        }

        $text = trim($message->body);
        $files = array_values(array_filter(
            $message->attachments,
            static fn (mixed $file): bool => is_array($file) && isset($file['id'], $file['name'], $file['contents']),
        ));

        if (mb_strlen($text) > self::MAX_TEXT) {
            return DeliveryResult::permanentFailure('whatsapp_too_long', 'WhatsApp takes up to 4,096 characters in one message, so nothing was sent. Shorten it, or send it in two parts.');
        }

        if ($text === '' && $files === []) {
            return DeliveryResult::permanentFailure('whatsapp_empty', 'There was nothing to send.');
        }

        $sent = null;

        if ($text !== '') {
            try {
                $sent = $this->messageId($this->client->post($token, $path, $this->base($to) + [
                    'type' => 'text',
                    'text' => ['preview_url' => false, 'body' => $text],
                ]));
            } catch (WhatsAppRequestException $exception) {
                return $this->failure($account, $exception);
            }
        }

        // Each file as a message of its own, after the words. A file that
        // does not go is said on the file; the words already went.
        $outcomes = [];
        $last = null;

        foreach ($files as $file) {
            try {
                $outcomes[$file['id']] = $this->sendFile($token, $account, $to, $file);
                $sent ??= $outcomes[$file['id']]['external_message_id'];
            } catch (WhatsAppRequestException $exception) {
                $last = $exception;
                $outcomes[$file['id']] = ['failure_reason' => $this->reason($exception)];
            }
        }

        if ($sent === null && $last !== null) {
            return $this->failure($account, $last, ['files' => $outcomes]);
        }

        return DeliveryResult::accepted($sent, $outcomes === [] ? [] : ['files' => $outcomes]);
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array{external_id: string, external_message_id: ?string}
     *
     * @throws WhatsAppRequestException
     */
    private function sendFile(string $token, ChannelAccount $account, string $to, array $file): array
    {
        $mime = mb_strtolower((string) ($file['mime_type'] ?? 'application/octet-stream'));
        $contents = ($file['contents'])();
        $media = $this->client->upload($token, $account->external_account_id.'/media', $contents, (string) $file['name'], $mime);
        $mediaId = is_scalar($media['id'] ?? null) ? (string) $media['id'] : '';

        if ($mediaId === '') {
            throw new WhatsAppRequestException('WhatsApp did not keep the file, so it was not sent.');
        }

        $kind = in_array($mime, self::IMAGE_TYPES, true) && strlen($contents) <= self::MAX_IMAGE_BYTES ? 'image' : 'document';
        $media = $kind === 'image' ? ['id' => $mediaId] : ['id' => $mediaId, 'filename' => (string) $file['name']];

        return [
            'external_id' => $mediaId,
            'external_message_id' => $this->messageId($this->client->post($token, $account->external_account_id.'/messages', $this->base($to) + [
                'type' => $kind,
                $kind => $media,
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>  $template  name, language, parameters and placeholders
     * @return array<string, mixed>
     */
    private function templatePayload(string $to, array $template): array
    {
        $parameters = array_values(is_array($template['parameters'] ?? null) ? $template['parameters'] : []);
        $placeholders = array_values(is_array($template['placeholders'] ?? null) ? $template['placeholders'] : []);
        $named = (bool) ($template['named'] ?? false);
        $values = [];

        foreach ($parameters as $index => $value) {
            $values[] = $named && isset($placeholders[$index])
                ? ['type' => 'text', 'parameter_name' => (string) $placeholders[$index], 'text' => (string) $value]
                : ['type' => 'text', 'text' => (string) $value];
        }

        return $this->base($to) + [
            'type' => 'template',
            'template' => array_filter([
                'name' => (string) ($template['name'] ?? ''),
                'language' => ['code' => (string) ($template['language'] ?? '')],
                'components' => $values === [] ? null : [['type' => 'body', 'parameters' => $values]],
            ], static fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function base(string $to): array
    {
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function messageId(array $answer): ?string
    {
        $id = $answer['messages'][0]['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function failure(ChannelAccount $account, WhatsAppRequestException $exception, array $data = []): DeliveryResult
    {
        if ($exception->metaCode === 131047) {
            return DeliveryResult::permanentFailure(WhatsApp::WINDOW_CLOSED_CODE, WhatsApp::WINDOW_CLOSED_MESSAGE, $data);
        }

        // A token Meta no longer accepts stops the connection claiming to
        // work, so the WhatsApp Inbox says what to fix.
        if ($exception->isTokenProblem()) {
            $this->connections->markFailing($account, 'Meta did not accept the access token: '.$exception->getMessage());
        }

        $code = 'whatsapp_'.($exception->metaCode ?? 'error');

        return $exception->retryable
            ? DeliveryResult::transientFailure($code, $this->reason($exception), $data)
            : DeliveryResult::permanentFailure($code, $this->reason($exception), $data);
    }

    private function reason(WhatsAppRequestException $exception): string
    {
        return $exception->metaCode === 131047
            ? WhatsApp::WINDOW_CLOSED_MESSAGE
            : Str::limit('WhatsApp did not take it: '.$exception->getMessage(), 250, '...');
    }

    private function account(OutboundMessage $message): ?ChannelAccount
    {
        $id = $message->context['channel_account_id'] ?? null;

        $account = is_string($id) && $id !== ''
            ? ChannelAccount::query()->forChannel(WhatsApp::CHANNEL)->whereKey($id)->first()
            : null;

        return $account ?? $this->connections->current();
    }
}
