<?php

declare(strict_types=1);

namespace Tests\Feature\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsAppConnectionTest extends TestCase
{
    use BuildsWhatsApp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWhatsApp();
    }

    public function test_with_nothing_connected_the_screen_gets_a_setup_state(): void
    {
        $this->actingAsUser($this->admin, $this->organization);

        $response = $this->getJson('/api/v1/whatsapp/connection')->assertOk();

        $response->assertJson(['data' => [
            'connected' => false,
            'status' => 'not_connected',
            'account_id' => null,
            'phone_number_id' => null,
            'webhook_url' => null,
            'secrets' => ['access_token' => false, 'app_secret' => false, 'verify_token' => false],
            'unread' => 0,
            'can_manage' => true,
        ]]);
        Http::assertNothingSent();
    }

    public function test_saving_checks_the_token_with_meta_and_never_returns_a_secret(): void
    {
        $this->fakeMetaAccepts();
        $this->actingAsUser($this->admin, $this->organization);

        $response = $this->save([
            'access_token' => self::ACCESS_TOKEN,
            'app_secret' => self::APP_SECRET,
            'verify_token' => self::VERIFY_TOKEN,
            'default_property_id' => $this->property->getKey(),
        ])->assertOk();

        $account = ChannelAccount::query()->sole();
        $response->assertJson(['data' => [
            'connected' => true,
            'status' => 'connected',
            'account_id' => $account->getKey(),
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'business_account_id' => self::BUSINESS_ACCOUNT_ID,
            'display_phone_number' => '+90 555 000 00 00',
            'verified_name' => 'Sea View Stays',
            'quality_rating' => 'GREEN',
            'default_property_id' => $this->property->getKey(),
            'webhook_url' => 'https://habitat.test/webhooks/whatsapp/'.$account->getKey(),
            'webhook_verified_at' => null,
            'last_error' => null,
            'secrets' => ['access_token' => true, 'app_secret' => true, 'verify_token' => true],
            'can_manage' => true,
        ]]);
        $this->assertNotNull($response->json('data.last_checked_at'));
        $this->assertNoSecretIn($response);

        // The token was checked against Meta, as a bearer token, before
        // anything was kept.
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::GRAPH.self::PHONE_NUMBER_ID.'?')
            && str_contains($request->url(), 'fields=display_phone_number%2Cverified_name%2Cquality_rating')
            && $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));

        // Kept encrypted: the stored column does not hold any secret as written.
        $stored = (string) DB::table('channel_accounts')->where('id', $account->getKey())->value('credentials');
        foreach ([self::ACCESS_TOKEN, self::APP_SECRET, self::VERIFY_TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertSame(self::ACCESS_TOKEN, $account->credential('access_token'));
        $this->assertSame('whatsapp', $account->channel);
        $this->assertSame(self::PHONE_NUMBER_ID, $account->external_account_id);

        // And never on a later read.
        $this->assertNoSecretIn($this->getJson('/api/v1/whatsapp/connection')->assertOk());
    }

    public function test_a_token_meta_refuses_saves_nothing(): void
    {
        Http::fake([
            self::GRAPH.self::PHONE_NUMBER_ID.'*' => Http::response($this->graphError(190, 'Invalid OAuth access token - Cannot parse access token'), 401),
        ]);
        $this->actingAsUser($this->admin, $this->organization);

        $response = $this->save([
            'access_token' => self::ACCESS_TOKEN,
            'app_secret' => self::APP_SECRET,
            'verify_token' => self::VERIFY_TOKEN,
        ])->assertUnprocessable()->assertJsonValidationErrors(['access_token']);

        $this->assertStringContainsString('Meta did not accept this access token', (string) $response->json('errors.access_token.0'));
        $this->assertNoSecretIn($response);
        $this->assertSame(0, ChannelAccount::query()->count());
    }

    public function test_a_number_outside_the_business_account_is_refused(): void
    {
        Http::fake([
            self::GRAPH.self::BUSINESS_ACCOUNT_ID.'/phone_numbers*' => Http::response(['data' => [['id' => '111111111111111']]]),
            self::GRAPH.self::PHONE_NUMBER_ID.'*' => Http::response(['display_phone_number' => '+90 555 000 00 00', 'verified_name' => 'Sea View Stays', 'id' => self::PHONE_NUMBER_ID]),
        ]);
        $this->actingAsUser($this->admin, $this->organization);

        $this->save([
            'access_token' => self::ACCESS_TOKEN,
            'app_secret' => self::APP_SECRET,
            'verify_token' => self::VERIFY_TOKEN,
        ])->assertUnprocessable()->assertJsonValidationErrors(['business_account_id']);

        $this->assertSame(0, ChannelAccount::query()->count());
    }

    public function test_the_first_connection_needs_every_secret_and_asks_meta_nothing_without_them(): void
    {
        $this->actingAsUser($this->admin, $this->organization);

        $this->save(['access_token' => self::ACCESS_TOKEN])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['app_secret', 'verify_token'])
            ->assertJsonMissingValidationErrors(['access_token']);

        $this->putJson('/api/v1/whatsapp/connection', ['phone_number_id' => 'not a number'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone_number_id', 'business_account_id', 'access_token', 'app_secret', 'verify_token']);

        Http::assertNothingSent();
        $this->assertSame(0, ChannelAccount::query()->count());
    }

    public function test_a_blank_secret_keeps_the_saved_one(): void
    {
        $account = $this->connectWhatsApp(['metadata' => ['webhook_verified_at' => now()->toIso8601String()]]);
        $this->fakeMetaAccepts();
        $this->actingAsUser($this->admin, $this->organization);

        $response = $this->save([
            'access_token' => '',
            'verify_token' => 'a-new-phrase',
        ])->assertOk();

        $account->refresh();
        $this->assertSame(self::ACCESS_TOKEN, $account->credential('access_token'));
        $this->assertSame(self::APP_SECRET, $account->credential('app_secret'));
        $this->assertSame('a-new-phrase', $account->credential('verify_token'));
        // A new phrase has to be verified by Meta again.
        $this->assertNull($response->json('data.webhook_verified_at'));
        $this->assertSame(1, ChannelAccount::query()->count());

        // Checked with the token that was kept.
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
        $this->assertStringNotContainsString('a-new-phrase', (string) $response->getContent());
    }

    public function test_check_asks_meta_again_and_keeps_its_refusal(): void
    {
        $this->connectWhatsApp();
        $this->actingAsUser($this->admin, $this->organization);

        // Refused once (an expired token), then accepted.
        Http::fake([self::GRAPH.self::PHONE_NUMBER_ID.'*' => Http::sequence()
            ->push($this->graphError(190, 'Error validating access token: Session has expired'), 401)
            ->push(['display_phone_number' => '+90 555 000 00 00', 'verified_name' => 'Sea View Stays', 'quality_rating' => 'YELLOW', 'id' => self::PHONE_NUMBER_ID]),
        ]);

        $refused = $this->postJson('/api/v1/whatsapp/connection/check')->assertOk();
        $refused->assertJson(['data' => ['connected' => false, 'status' => 'error']]);
        $this->assertStringContainsString('Meta did not accept this access token', (string) $refused->json('data.last_error'));
        $this->assertNoSecretIn($refused);

        $this->postJson('/api/v1/whatsapp/connection/check')
            ->assertOk()
            ->assertJson(['data' => ['connected' => true, 'status' => 'connected', 'quality_rating' => 'YELLOW', 'last_error' => null]]);
    }

    public function test_check_with_nothing_connected_is_not_found(): void
    {
        $this->actingAsUser($this->admin, $this->organization);

        $this->postJson('/api/v1/whatsapp/connection/check')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_disconnecting_forgets_the_credentials_and_keeps_the_conversations(): void
    {
        $account = $this->connectWhatsApp();
        $conversation = $this->whatsAppConversation($account);
        $this->actingAsUser($this->admin, $this->organization);

        $response = $this->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        $response->assertJson(['data' => [
            'connected' => false,
            'status' => 'not_connected',
            'secrets' => ['access_token' => false, 'app_secret' => false, 'verify_token' => false],
        ]]);
        $account->refresh();
        $this->assertSame(ChannelAccount::STATUS_DISCONNECTED, $account->status);
        $this->assertNull($account->credentials);
        $this->assertTrue($conversation->fresh()->exists);
        Http::assertNothingSent();
    }

    public function test_reading_follows_the_inbox_permission_and_changing_needs_channel_management(): void
    {
        $this->connectWhatsApp();

        // Reads the inbox, manages no channel.
        $reader = $this->createUser($this->organization, [RoleRegistry::READ_ONLY]);
        $this->actingAsUser($reader, $this->organization);
        $read = $this->getJson('/api/v1/whatsapp/connection')->assertOk()->assertJson(['data' => ['connected' => true, 'can_manage' => false]]);
        $this->assertNoSecretIn($read);
        $this->putJson('/api/v1/whatsapp/connection', ['phone_number_id' => self::PHONE_NUMBER_ID, 'business_account_id' => self::BUSINESS_ACCOUNT_ID])->assertForbidden();
        $this->postJson('/api/v1/whatsapp/connection/check')->assertForbidden();
        $this->deleteJson('/api/v1/whatsapp/connection')->assertForbidden();

        // Sends messages, manages no channel.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization);
        $this->getJson('/api/v1/whatsapp/connection')->assertOk()->assertJson(['data' => ['can_manage' => false]]);
        $this->deleteJson('/api/v1/whatsapp/connection')->assertForbidden();

        // Reads no inbox at all.
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->actingAsUser($cleaner, $this->organization);
        $this->getJson('/api/v1/whatsapp/connection')->assertForbidden();
        $this->getJson('/api/v1/whatsapp/templates')->assertForbidden();

        $this->actingForOrganization($this->organization);
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, ChannelAccount::query()->sole()->status);
        Http::assertNothingSent();
    }

    public function test_another_organizations_number_is_not_seen_or_changed(): void
    {
        $this->connectWhatsApp();

        $other = $this->createOrganization();
        $stranger = $this->createUser($other);
        $this->actingAsUser($stranger, $other);

        $this->getJson('/api/v1/whatsapp/connection')->assertOk()->assertJson(['data' => ['connected' => false, 'status' => 'not_connected']]);
        $this->postJson('/api/v1/whatsapp/connection/check')->assertNotFound();
        $this->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        $this->actingForOrganization($this->organization);
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, ChannelAccount::query()->sole()->status);
    }

    public function test_the_channels_screen_and_its_actions_leave_the_whatsapp_number_out(): void
    {
        $account = $this->connectWhatsApp();
        $this->actingAsUser($this->admin, $this->organization);

        $this->assertNotContains($account->getKey(), array_column($this->getJson('/api/v1/channels')->assertOk()->json('data'), 'id'));
        $this->getJson('/api/v1/channels/'.$account->getKey())->assertNotFound();
        $this->postJson('/api/v1/channels/'.$account->getKey().'/verify')->assertNotFound();
        $this->postJson('/api/v1/channels/'.$account->getKey().'/full-sync')->assertNotFound();

        $this->artisan('channels:pull')->assertSuccessful();
        $this->artisan('reservations:sync-statuses', ['--local' => true])->assertSuccessful();

        // The channel webhooks do not take it either.
        $this->call('POST', '/webhooks/channels/'.$account->getKey(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}')
            ->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function save(array $fields): TestResponse
    {
        return $this->putJson('/api/v1/whatsapp/connection', $fields + [
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'business_account_id' => self::BUSINESS_ACCOUNT_ID,
        ]);
    }

    private function fakeMetaAccepts(): void
    {
        Http::fake([
            self::GRAPH.self::BUSINESS_ACCOUNT_ID.'/phone_numbers*' => Http::response(['data' => [['id' => self::PHONE_NUMBER_ID]]]),
            self::GRAPH.self::BUSINESS_ACCOUNT_ID.'/subscribed_apps' => Http::response(['success' => true]),
            self::GRAPH.self::PHONE_NUMBER_ID.'*' => Http::response([
                'display_phone_number' => '+90 555 000 00 00',
                'verified_name' => 'Sea View Stays',
                'quality_rating' => 'GREEN',
                'id' => self::PHONE_NUMBER_ID,
            ]),
        ]);
    }

    private function assertNoSecretIn(TestResponse $response): void
    {
        $body = (string) $response->getContent();

        foreach ([self::ACCESS_TOKEN, self::APP_SECRET, self::VERIFY_TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }
}
