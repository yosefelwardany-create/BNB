<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use App\Domain\WhatsApp\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The organization's WhatsApp Business number: one channel account with the
 * channel `whatsapp`.
 *
 * Where things are kept on the row:
 *  - `credentials` (encrypted, never returned): access_token, app_secret,
 *    verify_token;
 *  - `external_account_id`: Meta's phone number ID;
 *  - `settings`: business_account_id, default_property_id;
 *  - `metadata`: what Meta says about the number (display number, verified
 *    name, quality rating) and when Meta last verified the webhook;
 *  - `last_verified_at`: the last successful check against Meta;
 *    `last_synced_at`: the last signed webhook accepted.
 *
 * Disconnecting forgets the credentials and keeps the row, so the
 * conversations that came through it still name it.
 */
class WhatsAppConnections
{
    /** The secrets, and what a person calls each. */
    public const SECRETS = [
        'access_token' => 'access token',
        'app_secret' => 'app secret',
        'verify_token' => 'verify token',
    ];

    private const NUMBER_FIELDS = 'display_phone_number,verified_name,quality_rating';

    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly AccessControl $access,
    ) {}

    /** The organization's WhatsApp account, connected or not. */
    public function current(): ?ChannelAccount
    {
        return ChannelAccount::query()
            ->forChannel(WhatsApp::CHANNEL)
            ->orderByRaw("CASE WHEN status = 'disconnected' THEN 1 ELSE 0 END")
            ->orderByDesc('updated_at')
            ->first();
    }

    /** Whether messages can go through this account now. */
    public function canSend(?ChannelAccount $account): bool
    {
        if ($account === null || $account->channel !== WhatsApp::CHANNEL || $account->status !== ChannelAccount::STATUS_CONNECTED) {
            return false;
        }

        $token = $account->credential('access_token');

        return is_string($token) && $token !== '' && $account->external_account_id !== null;
    }

    /** The account a WhatsApp conversation came through, else the organization's. */
    public function forConversation(Conversation $conversation): ?ChannelAccount
    {
        if ($conversation->channel !== WhatsApp::CHANNEL) {
            return null;
        }

        $account = $conversation->channel_account_id === null
            ? null
            : ChannelAccount::query()->forChannel(WhatsApp::CHANNEL)->whereKey($conversation->channel_account_id)->first();

        return $account ?? $this->current();
    }

    /**
     * Save the connection, after Meta has accepted the token and the ids.
     * Nothing is written when Meta refuses them.
     *
     * @param  array<string, mixed>  $input  validated: the two ids, the secrets
     *                                       (blank keeps the saved one) and the
     *                                       default property
     *
     * @throws ValidationException
     */
    public function save(User $by, array $input): ChannelAccount
    {
        $account = $this->current();
        $saved = $account?->credentials ?? [];
        $secrets = [];
        $missing = [];

        foreach (self::SECRETS as $key => $label) {
            $given = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
            $kept = is_string($saved[$key] ?? null) && $saved[$key] !== '' ? $saved[$key] : null;
            $secrets[$key] = $given !== '' ? $given : $kept;

            if ($secrets[$key] === null) {
                $missing[$key] = [sprintf('Enter the %s.', $label)];
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        $phoneNumberId = (string) $input['phone_number_id'];
        $businessAccountId = (string) $input['business_account_id'];
        $number = $this->askMeta((string) $secrets['access_token'], $phoneNumberId, $businessAccountId);

        // So Meta sends this business account's messages to the app's
        // webhook. Already so for most apps; a refusal here is not a reason
        // to refuse the connection.
        $subscribed = $this->subscribe((string) $secrets['access_token'], $businessAccountId);

        $account = DB::transaction(function () use ($account, $by, $input, $secrets, $saved, $phoneNumberId, $businessAccountId, $number, $subscribed): ChannelAccount {
            $account ??= new ChannelAccount([
                'channel' => WhatsApp::CHANNEL,
                'created_by_id' => $by->getKey(),
            ]);

            $wasConnected = $account->exists && $account->status === ChannelAccount::STATUS_CONNECTED;
            $metadata = array_replace($account->metadata ?? [], [
                'display_phone_number' => $this->text($number['display_phone_number'] ?? null),
                'verified_name' => $this->text($number['verified_name'] ?? null),
                'quality_rating' => $this->text($number['quality_rating'] ?? null),
                'webhook_subscribed' => $subscribed,
            ]);

            // Meta verified the webhook with the phrase it was given then; a
            // new phrase, or a new number, has to be verified again.
            if (($saved['verify_token'] ?? null) !== $secrets['verify_token'] || $account->external_account_id !== $phoneNumberId) {
                $metadata['webhook_verified_at'] = null;
            }

            $settings = array_replace($account->settings ?? [], ['business_account_id' => $businessAccountId]);

            if (array_key_exists('default_property_id', $input) || ! array_key_exists('default_property_id', $settings)) {
                $settings['default_property_id'] = $input['default_property_id'] ?? null;
            }

            $account->forceFill([
                'name' => Str::limit('WhatsApp '.($metadata['display_phone_number'] ?? $phoneNumberId), 120, ''),
                'external_account_id' => $phoneNumberId,
                'credentials' => $secrets,
                'status' => ChannelAccount::STATUS_CONNECTED,
                'connected_at' => $wasConnected && $account->connected_at !== null ? $account->connected_at : CarbonImmutable::now(),
                'last_verified_at' => CarbonImmutable::now(),
                'last_error' => null,
                // A number, not a channel that sells nights: nothing to import.
                'import_reservations' => false,
                'settings' => $settings,
                'metadata' => $metadata,
            ])->save();

            return $account;
        });

        WhatsAppTemplates::forget($account);

        return $account;
    }

    /**
     * Ask Meta again whether the saved token and number work. A refusal is
     * kept on the account; a moment when Meta could not be reached does not
     * mark the connection broken.
     */
    public function check(ChannelAccount $account): ChannelAccount
    {
        $token = $account->credential('access_token');

        if (! is_string($token) || $token === '' || $account->external_account_id === null) {
            $this->markFailing($account, 'No access token is saved. Enter one and save the connection.');

            return $account;
        }

        try {
            $number = $this->client->get($token, (string) $account->external_account_id, ['fields' => self::NUMBER_FIELDS]);
        } catch (WhatsAppRequestException $exception) {
            $account->forceFill([
                'status' => $exception->retryable ? $account->status : ChannelAccount::STATUS_ERROR,
                'last_error' => Str::limit($this->problem($exception), 250, ''),
            ])->save();

            return $account;
        }

        $account->forceFill([
            'status' => ChannelAccount::STATUS_CONNECTED,
            'last_verified_at' => CarbonImmutable::now(),
            'last_error' => null,
            'metadata' => array_replace($account->metadata ?? [], [
                'display_phone_number' => $this->text($number['display_phone_number'] ?? null),
                'verified_name' => $this->text($number['verified_name'] ?? null),
                'quality_rating' => $this->text($number['quality_rating'] ?? null),
            ]),
        ])->save();

        return $account;
    }

    /** Forget the credentials and stop. The conversations stay. */
    public function disconnect(ChannelAccount $account): ChannelAccount
    {
        $account->forceFill([
            'credentials' => null,
            'status' => ChannelAccount::STATUS_DISCONNECTED,
            'last_error' => null,
            'metadata' => array_replace($account->metadata ?? [], ['webhook_verified_at' => null]),
        ])->save();

        WhatsAppTemplates::forget($account);

        return $account;
    }

    /**
     * Meta refused the token while sending: the connection says so, and stops
     * claiming to be connected, until somebody saves a working token.
     */
    public function markFailing(ChannelAccount $account, string $problem): void
    {
        $account->forceFill([
            'status' => ChannelAccount::STATUS_ERROR,
            'last_error' => Str::limit($problem, 250, ''),
        ])->save();
    }

    /** The callback URL to paste into Meta. */
    public function webhookUrl(ChannelAccount $account): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/whatsapp/'.$account->getKey();
    }

    /**
     * The connection as the screens read it. Secrets only as "saved or not".
     *
     * @return array<string, mixed>
     */
    public function present(?ChannelAccount $account, User $user): array
    {
        $canManage = $this->access->allows($user, 'channels.manage');

        if ($account === null || $account->status === ChannelAccount::STATUS_DISCONNECTED) {
            return [
                'connected' => false,
                'status' => 'not_connected',
                'account_id' => null,
                'phone_number_id' => null,
                'business_account_id' => null,
                'display_phone_number' => null,
                'verified_name' => null,
                'quality_rating' => null,
                'default_property_id' => null,
                'webhook_url' => null,
                'webhook_verified_at' => null,
                'last_webhook_at' => null,
                'last_checked_at' => null,
                'last_error' => null,
                'secrets' => array_map(static fn (): bool => false, self::SECRETS),
                'unread' => 0,
                'can_manage' => $canManage,
            ];
        }

        $connected = $account->status === ChannelAccount::STATUS_CONNECTED;
        $credentials = $account->credentials ?? [];

        return [
            'connected' => $connected,
            'status' => $connected ? 'connected' : 'error',
            'account_id' => (string) $account->getKey(),
            'phone_number_id' => $account->external_account_id,
            'business_account_id' => $this->text($account->settings['business_account_id'] ?? null),
            'display_phone_number' => $this->text($account->metadata['display_phone_number'] ?? null),
            'verified_name' => $this->text($account->metadata['verified_name'] ?? null),
            'quality_rating' => $this->text($account->metadata['quality_rating'] ?? null),
            'default_property_id' => $this->text($account->settings['default_property_id'] ?? null),
            'webhook_url' => $this->webhookUrl($account),
            'webhook_verified_at' => $this->text($account->metadata['webhook_verified_at'] ?? null),
            'last_webhook_at' => $account->last_synced_at?->toIso8601String(),
            'last_checked_at' => $account->last_verified_at?->toIso8601String(),
            'last_error' => $account->last_error ?? ($connected ? null : 'The connection is not working. Check it, or save it again.'),
            'secrets' => array_map(
                static fn (string $key): bool => is_string($credentials[$key] ?? null) && $credentials[$key] !== '',
                array_combine(array_keys(self::SECRETS), array_keys(self::SECRETS)),
            ),
            'unread' => $this->unread($user),
            'can_manage' => $canManage,
        ];
    }

    /** Unread WhatsApp conversations this person may read. */
    private function unread(User $user): int
    {
        $restricted = $this->access->restrictedPropertyIds($user);

        return Conversation::query()
            ->where('channel', WhatsApp::CHANNEL)
            ->unread()
            ->when($restricted !== null, fn ($query) => $query->where(
                fn ($inner) => $inner->whereNull('property_id')->orWhereIn('property_id', $restricted ?? []),
            ))
            ->count();
    }

    /**
     * Meta's own answer about the number, and that it belongs to the business
     * account given, or the refusal as field errors.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function askMeta(string $token, string $phoneNumberId, string $businessAccountId): array
    {
        try {
            $number = $this->client->get($token, $phoneNumberId, ['fields' => self::NUMBER_FIELDS]);
        } catch (WhatsAppRequestException $exception) {
            throw ValidationException::withMessages([
                $this->fieldFor($exception, 'phone_number_id') => [$this->problem($exception, 'phone number ID')],
            ]);
        }

        try {
            $numbers = $this->client->get($token, $businessAccountId.'/phone_numbers', ['fields' => 'id', 'limit' => 100]);
        } catch (WhatsAppRequestException $exception) {
            throw ValidationException::withMessages([
                $this->fieldFor($exception, 'business_account_id') => [$this->problem($exception, 'WhatsApp Business Account ID')],
            ]);
        }

        $ids = array_map(
            static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : '',
            is_array($numbers['data'] ?? null) ? $numbers['data'] : [],
        );

        // Only when Meta listed every number: a long list on several pages
        // is not read to the end just to check this.
        if (! in_array($phoneNumberId, $ids, true) && empty($numbers['paging']['next'])) {
            throw ValidationException::withMessages([
                'business_account_id' => ['This phone number is not in that WhatsApp Business Account. Check both IDs in your Meta app under WhatsApp > API Setup.'],
            ]);
        }

        return $number;
    }

    private function subscribe(string $token, string $businessAccountId): bool
    {
        try {
            $answer = $this->client->post($token, $businessAccountId.'/subscribed_apps');
        } catch (WhatsAppRequestException) {
            return false;
        }

        return ($answer['success'] ?? false) === true;
    }

    /** Which field a refusal is about. */
    private function fieldFor(WhatsAppRequestException $exception, string $idField): string
    {
        return match (true) {
            $exception->isTokenProblem(), $exception->isPermissionProblem() => 'access_token',
            $exception->retryable => 'connection',
            default => $idField,
        };
    }

    /** A refusal as a sentence for the person connecting: never a secret. */
    private function problem(WhatsAppRequestException $exception, string $id = 'phone number ID'): string
    {
        return match (true) {
            $exception->isTokenProblem() => 'Meta did not accept this access token: '.$exception->getMessage(),
            $exception->isPermissionProblem() => 'This access token may not manage WhatsApp. Give it the whatsapp_business_messaging and whatsapp_business_management permissions. Meta said: '.$exception->getMessage(),
            $exception->retryable => 'Meta could not be asked just now, so nothing was saved. Try again in a minute. ('.$exception->getMessage().')',
            $exception->isUnknownObject() => sprintf('Meta does not know this %s, or the access token cannot reach it.', $id),
            default => 'Meta refused the connection: '.$exception->getMessage(),
        };
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
