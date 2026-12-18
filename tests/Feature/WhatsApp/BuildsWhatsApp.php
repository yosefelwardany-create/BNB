<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * A WhatsApp Business number for one organization, and Meta's side of it
 * faked: nothing here reaches Meta. Every test that uses it calls
 * Http::preventStrayRequests, so a request nobody faked fails the test.
 */
trait BuildsWhatsApp
{
    protected const GRAPH = 'https://graph.facebook.com/v23.0/';

    protected const PHONE_NUMBER_ID = '106540352242922';

    protected const BUSINESS_ACCOUNT_ID = '102290129340398';

    protected const ACCESS_TOKEN = 'test-access-token-not-a-real-one';

    protected const APP_SECRET = 'test-app-secret-not-a-real-one';

    protected const VERIFY_TOKEN = 'test-verify-phrase';

    /** The customer's WhatsApp id: their number in international form, digits only. */
    protected const WA_ID = '905551234567';

    protected Organization $organization;

    protected User $admin;

    protected Property $property;

    protected Listing $listing;

    protected function setUpWhatsApp(): void
    {
        // Recorded and faked from the start, with no answer for anything:
        // each test fakes the Meta calls it expects, and any other request
        // fails it.
        Http::fake([]);
        Http::preventStrayRequests();
        Storage::fake(AttachmentStorage::DISK);

        config([
            'app.url' => 'https://habitat.test',
            'services.whatsapp.graph_url' => 'https://graph.facebook.com',
            'services.whatsapp.graph_version' => 'v23.0',
        ]);

        $this->organization = $this->createOrganization(['timezone' => 'UTC']);
        $this->admin = $this->createUser($this->organization);
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Sea View House']);
        $this->listing = Listing::factory()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->property->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function connectWhatsApp(array $attributes = []): ChannelAccount
    {
        $account = ChannelAccount::query()->create(array_replace([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'whatsapp',
            'name' => 'WhatsApp +90 555 000 00 00',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'external_account_id' => self::PHONE_NUMBER_ID,
            'credentials' => [
                'access_token' => self::ACCESS_TOKEN,
                'app_secret' => self::APP_SECRET,
                'verify_token' => self::VERIFY_TOKEN,
            ],
            'import_reservations' => false,
            'settings' => ['business_account_id' => self::BUSINESS_ACCOUNT_ID, 'default_property_id' => null],
            'metadata' => ['display_phone_number' => '+90 555 000 00 00', 'verified_name' => 'Sea View Stays', 'quality_rating' => 'GREEN'],
        ], $attributes));

        return $account->refresh();
    }

    /**
     * A WhatsApp conversation the customer last wrote on at the time given
     * (an hour ago by default, so its window is open).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function whatsAppConversation(ChannelAccount $account, ?CarbonImmutable $lastWrote = null, array $attributes = []): Conversation
    {
        $wrote = $lastWrote ?? CarbonImmutable::now()->subHour();

        $conversation = Conversation::query()->create(array_replace([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'listing_id' => $this->listing->getKey(),
            'participant_type' => 'guest',
            'status' => Conversation::STATUS_OPEN,
            'channel' => 'whatsapp',
            'channel_account_id' => $account->getKey(),
            'external_thread_id' => self::WA_ID,
            'subject' => 'Ayse Yilmaz',
            'metadata' => ['whatsapp' => [
                'wa_id' => self::WA_ID,
                'phone' => '+'.self::WA_ID,
                'profile_name' => 'Ayse Yilmaz',
                'last_customer_message_at' => $wrote->toIso8601String(),
            ]],
        ], $attributes));

        $conversation->forceFill(['last_inbound_at' => $wrote, 'last_message_at' => $wrote])->save();

        return $conversation->refresh();
    }

    /**
     * Post an event the way Meta does: the raw JSON body, signed with the app
     * secret. The tenant is bound again afterwards for the test's own reads.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function webhook(ChannelAccount $account, array $payload, ?string $secret = self::APP_SECRET): TestResponse
    {
        $body = (string) json_encode($payload);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($secret !== null) {
            $server['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        $response = $this->call('POST', '/webhooks/whatsapp/'.$account->getKey(), [], [], [], $server, $body);

        $this->actingForOrganization($this->organization);

        return $response;
    }

    /**
     * Meta's envelope around customers' messages.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    protected function messagesEvent(array $messages, string $from = self::WA_ID, ?string $name = 'Ayse Yilmaz', string $phoneNumberId = self::PHONE_NUMBER_ID): array
    {
        return $this->envelope([
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '905550000000', 'phone_number_id' => $phoneNumberId],
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
            'messages' => array_map(static fn (array $message): array => $message + ['from' => $from], $messages),
        ]);
    }

    /**
     * Meta's envelope around delivery reports for our messages.
     *
     * @param  list<array<string, mixed>>  $statuses
     * @return array<string, mixed>
     */
    protected function statusesEvent(array $statuses): array
    {
        return $this->envelope([
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '905550000000', 'phone_number_id' => self::PHONE_NUMBER_ID],
            'statuses' => array_map(static fn (array $status): array => $status + [
                'timestamp' => (string) CarbonImmutable::now()->getTimestamp(),
                'recipient_id' => self::WA_ID,
            ], $statuses),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function text(string $body, string $id = 'wamid.HBgMOTA1NTUxMjM0NTY3FQIAEhgUM0EB', ?CarbonImmutable $at = null): array
    {
        return [
            'id' => $id,
            'timestamp' => (string) ($at ?? CarbonImmutable::now())->getTimestamp(),
            'type' => 'text',
            'text' => ['body' => $body],
        ];
    }

    /**
     * Meta taking a message and giving its id back.
     *
     * @return array<string, mixed>
     */
    protected function accepted(string $wamid = 'wamid.OUT.1'): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'contacts' => [['input' => self::WA_ID, 'wa_id' => self::WA_ID]],
            'messages' => [['id' => $wamid]],
        ];
    }

    /**
     * Meta's error body.
     *
     * @return array<string, mixed>
     */
    protected function graphError(int $code, string $message, ?string $details = null): array
    {
        return ['error' => array_filter([
            'message' => $message,
            'type' => 'OAuthException',
            'code' => $code,
            'error_data' => $details === null ? null : ['messaging_product' => 'whatsapp', 'details' => $details],
            'fbtrace_id' => 'AbCdEf123',
        ], static fn (mixed $value): bool => $value !== null)];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function envelope(array $value): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => self::BUSINESS_ACCOUNT_ID,
                'changes' => [['value' => $value, 'field' => 'messages']],
            ]],
        ];
    }
}
