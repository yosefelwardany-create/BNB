<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Jobs\TranslateGuestMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * "Translate this chat": translation for one conversation, on or off, apart
 * from the account's choice. It changes how the thread is read and queues
 * its guest messages; it never sends anything.
 *
 * Fixtures are invented; the provider is scripted, so no model is called.
 */
class ChatTranslationToggleTest extends TestCase
{
    use RefreshDatabase;

    private const PORTUGUESE = 'Olá! A casa tem estacionamento? Chegamos às 15h.';

    private const ENGLISH = 'Hello! Does the house have parking? We arrive at 3pm.';

    private Organization $organization;

    private Property $property;

    private User $staff;

    private ScriptedAIProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->provider = (new ScriptedAIProvider)->translatesAs('pt', self::ENGLISH);
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn (): ScriptedAIProvider => $this->provider);
        config(['pms.providers.ai' => 'scripted']);
    }

    public function test_a_chat_can_be_translated_when_the_account_does_not_translate(): void
    {
        $this->accountTranslates(false);
        $conversation = $this->thread();
        $message = app(ConversationService::class)->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $this->assertNull($message->fresh()->metadata['translation'] ?? null);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.enabled', false)
            ->assertJsonPath('data.translation.account_enabled', false)
            ->assertJsonPath('data.translation.target_language', null);

        Queue::fake();

        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.chat_mode', MessageTranslations::CHAT_ON)
            ->assertJsonPath('data.target_language', 'en')
            ->assertJsonPath('data.queued', 1)
            ->assertJsonPath('was_sent', false);

        $this->assertSame(MessageTranslations::CHAT_ON, $conversation->fresh()->getAttribute('translation_mode'));
        Queue::assertPushed(TranslateGuestMessages::class, fn (TranslateGuestMessages $job): bool => $job->messageIds === [$message->getKey()]);

        // The queued job, run, translates this chat into the account's language.
        (new TranslateGuestMessages((string) $this->organization->getKey(), (string) $conversation->getKey(), [(string) $message->getKey()]))
            ->handle(app(TenantContext::class), app(MessageTranslations::class));
        $this->assertSame(self::ENGLISH, $message->fresh()->metadata['translation']['text']);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.enabled', true)
            ->assertJsonPath('data.translation.chat_mode', 'on')
            ->assertJsonPath('data.translation.target_language', 'en')
            ->assertJsonPath('data.messages.0.translation.text', self::ENGLISH);

        // Other chats still follow the account.
        $this->asStaff()->getJson('/api/v1/conversations/'.$this->thread()->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.enabled', false);
    }

    public function test_new_guest_messages_in_a_translated_chat_are_translated_as_they_land(): void
    {
        $this->accountTranslates(false);
        $conversation = $this->thread();
        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => true])->assertOk();

        $message = app(ConversationService::class)->recordInbound($conversation->fresh(), ['body' => self::PORTUGUESE]);

        $this->assertSame('translated', $message->fresh()->metadata['translation']['status']);
    }

    public function test_turning_it_back_off_follows_the_account_again_and_hides_the_translations(): void
    {
        $this->accountTranslates(false);
        $conversation = $this->thread();
        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => true])->assertOk();

        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.chat_mode', null);

        $this->assertNull($conversation->fresh()->getAttribute('translation_mode'));
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.target_language', null);
    }

    public function test_a_chat_can_be_left_untranslated_when_the_account_translates(): void
    {
        $conversation = $this->thread();
        $translated = app(ConversationService::class)->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $this->assertSame('translated', $translated->fresh()->metadata['translation']['status']);

        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.chat_mode', MessageTranslations::CHAT_OFF)
            ->assertJsonPath('data.account_enabled', true);

        // The thread no longer offers translations, and the list line is the
        // guest's own words.
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.enabled', false)
            ->assertJsonPath('data.translation.target_language', null);
        $row = collect($this->asStaff()->getJson('/api/v1/conversations')->assertOk()->json('data'))->firstWhere('id', $conversation->getKey());
        $this->assertNull($row['last_message_translation']);

        // A new message in that chat is not sent for translation.
        $asked = count($this->provider->translationsAsked);
        $later = app(ConversationService::class)->recordInbound($conversation->fresh(), ['body' => 'Obrigado! Até amanhã.']);
        $this->assertNull($later->fresh()->metadata['translation'] ?? null);
        $this->assertCount($asked, $this->provider->translationsAsked);

        // Switching it on again goes back to following the account.
        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.chat_mode', null)
            ->assertJsonPath('data.enabled', true);
    }

    public function test_reading_the_thread_is_what_it_takes_and_nothing_is_sent(): void
    {
        $conversation = $this->thread();
        $before = Message::query()->count();

        $accountant = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);
        $this->actingAsUser($accountant, $this->organization)->patchJson($this->url($conversation), ['enabled' => false])->assertForbidden();

        [$other] = [Property::factory()->active()->create(['organization_id' => $this->organization->getKey()])];
        $kept = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $kept->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->getKey());
        $this->actingAsUser($kept, $this->organization)->patchJson($this->url($conversation), ['enabled' => false])->assertForbidden();

        $this->asStaff()->patchJson($this->url($conversation), [])->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->asStaff()->patchJson($this->url($conversation), ['enabled' => false])->assertOk();

        $this->assertSame($before, Message::query()->count());
    }

    private function accountTranslates(bool $on): void
    {
        $this->organization->putSetting(MessageTranslations::SETTING, $on ? null : MessageTranslations::OFF);
        $this->organization->save();
    }

    private function thread(): Conversation
    {
        return Conversation::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $this->property->getKey(),
            'participant_type' => 'guest',
            'subject' => 'Marta Example',
            'status' => 'open',
        ]);
    }

    private function url(Conversation $conversation): string
    {
        return '/api/v1/conversations/'.$conversation->getKey().'/translation';
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }
}
