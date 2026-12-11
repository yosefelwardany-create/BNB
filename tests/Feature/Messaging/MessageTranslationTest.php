<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Jobs\TranslateGuestMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Guest messages in the account's language, and replies in the guest's.
 *
 * A guest writing in Portuguese is read in English with the original a click
 * away; a reply written in English can be sent in Portuguese once the person
 * has read the translation. Nothing here reaches a guest: threads without a
 * channel are delivered by the simulated transport, and translating a reply
 * sends nothing at all.
 *
 * Fixtures are invented; the provider is scripted, so no model is called.
 */
class MessageTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const PORTUGUESE = 'Olá! A casa tem estacionamento? Chegamos às 15h.';

    private const ENGLISH = 'Hello! Does the house have parking? We arrive at 3pm.';

    private Organization $organization;

    private Property $property;

    private User $staff;

    private ConversationService $conversations;

    private ScriptedAIProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->property = Property::factory()->active()->create(['organization_id' => $this->organization->getKey()]);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->conversations = $this->app->make(ConversationService::class);

        $this->provider = (new ScriptedAIProvider)->translatesAs('pt', self::ENGLISH);
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn (): ScriptedAIProvider => $this->provider);
        config(['pms.providers.ai' => 'scripted']);
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    public function test_a_portuguese_guest_message_is_translated_after_it_is_saved(): void
    {
        $message = $this->conversations->recordInbound($this->thread(), ['body' => self::PORTUGUESE]);

        $stored = $message->fresh()->metadata['translation'];
        $this->assertSame('translated', $stored['status']);
        $this->assertSame('pt', $stored['source_language']);
        $this->assertSame('en', $stored['target_language']);
        $this->assertSame(self::ENGLISH, $stored['text']);
        $this->assertSame('scripted', $stored['provider']);
        $this->assertNotEmpty($stored['translated_at']);

        // The guest's own words are untouched.
        $this->assertSame(self::PORTUGUESE, $message->fresh()->body);
        $this->assertCount(1, $this->provider->translationsAsked);
        $this->assertSame(['text' => self::PORTUGUESE, 'target' => 'en'], $this->provider->translationsAsked[0]);
    }

    public function test_the_thread_shows_the_translation_beside_the_original(): void
    {
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.id', $message->getKey())
            ->assertJsonPath('data.messages.0.body', self::PORTUGUESE)
            ->assertJsonPath('data.messages.0.translation.status', 'translated')
            ->assertJsonPath('data.messages.0.translation.text', self::ENGLISH)
            ->assertJsonPath('data.messages.0.translation.source_language', 'pt')
            ->assertJsonPath('data.messages.0.translation.source_language_name', 'Portuguese')
            ->assertJsonPath('data.translation.available', true)
            ->assertJsonPath('data.translation.target_language', 'en')
            ->assertJsonPath('data.translation.guest_language', 'pt')
            ->assertJsonPath('data.translation.guest_language_name', 'Portuguese')
            ->assertJsonPath('data.translation.pending', 0);

        // The list shows the translated line, read from the thread itself.
        $this->asStaff()->getJson('/api/v1/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.last_message_translation.text', self::ENGLISH)
            ->assertJsonPath('data.0.last_message_translation.source_language_name', 'Portuguese');
    }

    public function test_plain_english_is_never_sent_for_translation(): void
    {
        $message = $this->conversations->recordInbound($this->thread(), [
            'body' => 'Hi there, thanks for having us. What time can we check in tomorrow?',
        ]);

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);
    }

    public function test_text_the_model_says_is_already_english_is_remembered_and_not_asked_again(): void
    {
        $this->provider->translatesAs('en', '');
        $conversation = $this->thread();
        // Too short to call English without asking.
        $message = $this->conversations->recordInbound($conversation, ['body' => 'Is there parking?']);

        $this->assertSame('same_language', $message->fresh()->metadata['translation']['status']);
        $this->assertCount(1, $this->provider->translationsAsked);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.translation.status', 'same_language')
            ->assertJsonPath('data.messages.0.translation.text', null)
            ->assertJsonPath('data.translation.guest_language', 'en')
            ->assertJsonPath('data.translation.pending', 0);

        $this->assertCount(1, $this->provider->translationsAsked);
    }

    public function test_messages_with_no_words_are_left_alone(): void
    {
        $message = $this->conversations->recordInbound($this->thread(), ['body' => '👍 15:00 https://example.com/map']);

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);
    }

    public function test_only_the_guests_words_are_translated_never_the_lines_naming_their_photos(): void
    {
        // A Channex message keeps a line per photo after the words; those
        // are shown as photos, so they are neither sent to the model nor
        // shown again inside the translation.
        $conversation = $this->thread();
        $conversation->update(['channel' => 'channex']);
        $link = 'https://app.channex.io/api/v1/attachments/photo-1.jpg';

        $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE."\nAttachment: {$link}", 'channel' => 'channex']);
        $photoOnly = $this->conversations->recordInbound($conversation, ['body' => "Attachment: {$link}", 'channel' => 'channex']);

        $this->assertSame([['text' => self::PORTUGUESE, 'target' => 'en']], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $photoOnly->fresh()->metadata ?? []);
    }

    public function test_notes_and_our_own_replies_are_not_translated(): void
    {
        $conversation = $this->thread();
        $this->asStaff();

        $note = $this->conversations->addNote($conversation, 'A hóspede chega mais tarde, confirmar com a limpeza.');
        $reply = $this->conversations->send($conversation->fresh(), ['body' => 'Olá Marta, sim, há estacionamento na rua.']);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk();

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $note->fresh()->metadata ?? []);
        $this->assertArrayNotHasKey('translation', $reply->fresh()->metadata ?? []);
    }

    public function test_an_owner_writing_in_another_language_is_not_translated_as_a_guest(): void
    {
        $message = $this->conversations->recordInbound($this->thread(), ['body' => self::PORTUGUESE, 'author_type' => 'owner']);

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);
    }

    public function test_a_message_is_translated_once_however_often_it_is_asked_for(): void
    {
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $first = $message->fresh()->metadata['translation'];

        TranslateGuestMessages::dispatchSync((string) $this->organization->getKey(), (string) $conversation->getKey(), [(string) $message->getKey()]);
        $this->app->make(MessageTranslations::class)->translate($message->fresh());
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk();
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk();

        $this->assertCount(1, $this->provider->translationsAsked);
        $this->assertSame($first, $message->fresh()->metadata['translation']);
    }

    public function test_a_new_target_language_is_a_new_translation(): void
    {
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $this->assertSame('en', $message->fresh()->metadata['translation']['target_language']);

        $this->asStaff()->patchJson('/api/v1/translation', ['translate_into' => 'fr'])->assertOk();
        $this->provider->translatesAs('pt', 'Bonjour ! La maison a-t-elle un parking ?');
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())->assertOk();

        $stored = $message->fresh()->metadata['translation'];
        $this->assertSame('fr', $stored['target_language']);
        $this->assertSame('Bonjour ! La maison a-t-elle un parking ?', $stored['text']);
        $this->assertSame(['en', 'fr'], array_column($this->provider->translationsAsked, 'target'));
    }

    public function test_no_live_model_stores_nothing_and_says_so(): void
    {
        $this->provider->notLive();
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.available', false)
            ->assertJsonPath('data.translation.reason', 'Scripted for a test.')
            ->assertJsonPath('data.translation.pending', 0)
            ->assertJsonMissingPath('data.messages.0.translation');

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);
    }

    public function test_the_local_provider_never_fakes_a_translation(): void
    {
        config(['pms.providers.ai' => 'echo']);
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.available', false);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', [
            'text' => 'Yes, there is parking on the street.',
            'language' => 'pt',
        ])->assertOk()->assertJsonPath('data', null)
            ->assertJsonPath('reason', fn (string $reason): bool => str_starts_with($reason, 'Translation unavailable.'));
    }

    public function test_a_failed_translation_is_marked_and_tried_again_later(): void
    {
        $this->provider->refuseTranslation();
        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->assertSame('failed', $message->fresh()->metadata['translation']['status']);
        $this->assertArrayNotHasKey('text', $message->fresh()->metadata['translation']);

        // Opened straight away: not asked again, and nothing pending.
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.translation.status', 'failed')
            ->assertJsonPath('data.translation.pending', 0);
        $this->assertCount(1, $this->provider->translationsAsked);

        // Opened again later, with the model back.
        $this->travel(MessageTranslations::RETRY_AFTER_MINUTES + 1)->minutes();
        $this->provider->translatesAs('pt', self::ENGLISH);
        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.translation.status', 'translated');
        $this->assertCount(2, $this->provider->translationsAsked);
    }

    public function test_switched_off_nothing_is_translated(): void
    {
        $this->asStaff()->patchJson('/api/v1/translation', ['translate_into' => 'off'])
            ->assertOk()
            ->assertJsonPath('data.target_language', null);

        $conversation = $this->thread();
        $message = $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.target_language', null)
            ->assertJsonPath('data.translation.available', false)
            ->assertJsonPath('data.translation.reason', null);

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $message->fresh()->metadata ?? []);
    }

    public function test_history_from_an_import_waits_to_be_opened(): void
    {
        $conversation = $this->thread();
        $old = $this->conversations->recordInbound($conversation, [
            'body' => self::PORTUGUESE,
            'sent_at' => CarbonImmutable::now()->subDays(40),
        ]);

        $this->assertSame([], $this->provider->translationsAsked);
        $this->assertArrayNotHasKey('translation', $old->fresh()->metadata ?? []);

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.translation.text', self::ENGLISH);
    }

    public function test_opening_a_thread_queues_at_most_its_latest_thirty_guest_messages_without_waiting(): void
    {
        $conversation = $this->thread();

        // History from an import: written long before the window in which
        // arrivals are translated, so nothing was queued as it landed.
        foreach (range(1, 35) as $n) {
            $this->conversations->recordInbound($conversation, [
                'body' => self::PORTUGUESE." ($n)",
                'sent_at' => CarbonImmutable::now()->subDays(10)->addMinutes($n),
            ]);
        }
        $this->assertSame([], $this->provider->translationsAsked);

        $this->asStaff();
        $this->conversations->addNote($conversation->fresh(), 'Nota interna em português, não traduzir.');

        Queue::fake();

        $this->asStaff()->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk()
            ->assertJsonPath('data.translation.pending', MessageTranslations::THREAD_LIMIT)
            ->assertJsonMissingPath('data.messages.0.translation');

        Queue::assertPushed(TranslateGuestMessages::class, 1);
        Queue::assertPushed(TranslateGuestMessages::class, function (TranslateGuestMessages $job) use ($conversation): bool {
            $latest = Message::query()->where('conversation_id', $conversation->getKey())
                ->where('direction', Message::INBOUND)->orderByDesc('created_at')->orderByDesc('id')->limit(30)->pluck('id')->sort()->values()->all();
            $queued = collect($job->messageIds)->sort()->values()->all();

            return $job->conversationId === $conversation->getKey() && count($job->messageIds) === 30 && $queued === $latest;
        });
        $this->assertSame([], $this->provider->translationsAsked);
    }

    public function test_a_restricted_login_cannot_open_another_propertys_thread_to_translate_it(): void
    {
        $conversation = $this->thread();
        Queue::fake();
        $this->conversations->recordInbound($conversation, [
            'body' => self::PORTUGUESE,
            'sent_at' => CarbonImmutable::now()->subDays(10),
        ]);

        $limited = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $membership = $limited->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach(Property::factory()->active()->create(['organization_id' => $this->organization->getKey()])->getKey());

        $this->actingAsUser($limited, $this->organization)
            ->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertForbidden();
        $this->actingAsUser($limited, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', ['text' => 'Yes.', 'language' => 'pt'])
            ->assertForbidden();

        Queue::assertNotPushed(TranslateGuestMessages::class);
    }

    public function test_older_history_is_translated_only_by_the_opt_in_command_and_within_its_limit(): void
    {
        $conversation = $this->thread();
        foreach (range(1, 3) as $n) {
            $this->conversations->recordInbound($conversation, [
                'body' => self::PORTUGUESE." ($n)",
                'sent_at' => CarbonImmutable::now()->subDays(10),
            ]);
        }

        $this->artisan('messages:translate')->assertFailed();
        $this->artisan('messages:translate', ['--organization' => $this->organization->getKey(), '--dry-run' => true])
            ->expectsOutputToContain('3 guest message(s) would be translated into en.')
            ->assertSuccessful();
        $this->assertSame([], $this->provider->translationsAsked);

        $this->artisan('messages:translate', ['--organization' => $this->organization->getKey(), '--limit' => 2])
            ->expectsOutputToContain('Translated 2;')
            ->assertSuccessful();
        $this->assertCount(2, $this->provider->translationsAsked);

        $this->artisan('messages:translate', ['--organization' => $this->organization->getKey()])
            ->expectsOutputToContain('Translated 1;')
            ->assertSuccessful();
        $this->assertCount(3, $this->provider->translationsAsked);
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    public function test_a_reply_is_translated_into_the_guests_language_and_nothing_is_sent(): void
    {
        $conversation = $this->thread();
        $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $before = Message::query()->where('conversation_id', $conversation->getKey())->count();

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', [
            'text' => 'Yes, there is free parking on the street.',
        ])
            ->assertOk()
            ->assertJsonPath('data.text', '[Portuguese] Yes, there is free parking on the street.')
            ->assertJsonPath('data.source_language', 'en')
            ->assertJsonPath('data.target_language', 'pt')
            ->assertJsonPath('data.target_language_name', 'Portuguese')
            ->assertJsonPath('was_sent', false);

        $this->assertSame(['text' => 'Yes, there is free parking on the street.', 'target' => 'Portuguese', 'source' => 'English'], $this->provider->repliesTranslated[0]);
        $this->assertSame($before, Message::query()->where('conversation_id', $conversation->getKey())->count());
        $this->assertSame(0, ScheduledMessage::query()->count());
    }

    public function test_translating_a_reply_needs_the_permission_to_send(): void
    {
        $conversation = $this->thread();
        $reader = $this->createUser($this->organization, [RoleRegistry::STAFF]);

        $this->actingAsUser($reader, $this->organization)
            ->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', ['text' => 'Yes.', 'language' => 'pt'])
            ->assertForbidden();

        // Reading the thread, and its translations, is enough for them.
        $this->actingAsUser($reader, $this->organization)
            ->getJson('/api/v1/conversations/'.$conversation->getKey())
            ->assertOk();

        $this->assertSame([], $this->provider->repliesTranslated);
    }

    public function test_without_a_known_guest_language_there_is_nothing_to_translate_into(): void
    {
        $conversation = $this->thread();

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', ['text' => 'Hello.'])
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('reason', 'This guest’s language is not known yet, so there is nothing to translate into.');

        $this->assertSame([], $this->provider->repliesTranslated);
    }

    public function test_a_model_that_fails_says_translation_unavailable(): void
    {
        $conversation = $this->thread();
        $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);
        $this->provider->refuseTranslation('Claude is at its request limit. Please try again shortly.');

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/translate-reply', ['text' => 'Hello.'])
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('reason', 'Translation unavailable. Claude is at its request limit. Please try again shortly.');
    }

    public function test_a_reply_sent_in_translation_keeps_what_the_person_wrote(): void
    {
        $conversation = $this->thread();
        $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $response = $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/messages', [
            'body' => 'Sim, há estacionamento gratuito na rua.',
            'translation' => [
                'original' => 'Yes, there is free parking on the street.',
                'source_language' => 'en',
                'target_language' => 'pt',
                'provider' => 'scripted',
                'edited' => true,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.body', 'Sim, há estacionamento gratuito na rua.')
            ->assertJsonPath('data.sent_translation.original', 'Yes, there is free parking on the street.')
            ->assertJsonPath('data.sent_translation.target_language_name', 'Portuguese')
            ->assertJsonPath('data.sent_translation.edited', true)
            ->assertJsonPath('data.language', 'pt');

        $sent = Message::query()->findOrFail($response->json('data.id'));
        $this->assertSame('Yes, there is free parking on the street.', $sent->metadata['sent_translation']['original']);
        $this->assertSame($this->staff->getKey(), $sent->metadata['sent_translation']['confirmed_by_id']);
        $this->assertSame(Message::OUTBOUND, $sent->direction);
        // Sent once, as the person confirmed it; nothing translated it again.
        $this->assertSame([], $this->provider->repliesTranslated);
    }

    public function test_a_reply_scheduled_in_translation_carries_the_original_to_the_sent_message(): void
    {
        $conversation = $this->thread();
        $this->conversations->recordInbound($conversation, ['body' => self::PORTUGUESE]);

        $this->asStaff()->postJson('/api/v1/conversations/'.$conversation->getKey().'/scheduled', [
            'body' => 'Até amanhã!',
            'send_at' => CarbonImmutable::now()->addHour()->toIso8601String(),
            'translation' => ['original' => 'See you tomorrow!', 'source_language' => 'en', 'target_language' => 'pt'],
        ])->assertCreated()
            ->assertJsonPath('data.translation.original', 'See you tomorrow!')
            ->assertJsonPath('data.translation.target_language_name', 'Portuguese');

        $this->travel(2)->hours();
        $this->artisan('messages:send-scheduled')->assertSuccessful();

        $sent = Message::query()->where('conversation_id', $conversation->getKey())->where('direction', Message::OUTBOUND)->firstOrFail();
        $this->assertSame('Até amanhã!', $sent->body);
        $this->assertSame('See you tomorrow!', $sent->metadata['sent_translation']['original']);
        $this->assertSame('pt', $sent->language);
    }

    // ------------------------------------------------------------------
    // The account's choice
    // ------------------------------------------------------------------

    public function test_the_account_starts_in_its_own_language_and_a_change_is_recorded(): void
    {
        $this->asStaff()->getJson('/api/v1/translation')
            ->assertOk()
            ->assertJsonPath('data.translate_into', 'en')
            ->assertJsonPath('data.target_language', 'en')
            ->assertJsonPath('data.target_language_name', 'English')
            ->assertJsonPath('data.available', true);

        $this->asStaff()->patchJson('/api/v1/translation', ['translate_into' => 'de'])
            ->assertOk()
            ->assertJsonPath('data.target_language', 'de')
            ->assertJsonPath('message', 'Guest messages will be translated into German.');

        $this->assertSame('de', $this->organization->fresh()->setting(MessageTranslations::SETTING));
        $log = AuditLog::query()->where('action', 'organization.translation_updated')->sole();
        $this->assertSame($this->staff->getKey(), $log->user_id);
        $this->assertSame(['translate_into' => 'de'], $log->new_values);

        // Back to the account's own language is stored as "follow the account".
        $this->asStaff()->patchJson('/api/v1/translation', ['translate_into' => 'en'])->assertOk();
        $this->assertNull($this->organization->fresh()->setting(MessageTranslations::SETTING));

        $this->asStaff()->patchJson('/api/v1/translation', ['translate_into' => 'klingon'])->assertUnprocessable();
    }

    public function test_only_those_who_change_the_account_change_its_language(): void
    {
        $reader = $this->createUser($this->organization, [RoleRegistry::STAFF]);

        $this->actingAsUser($reader, $this->organization)->getJson('/api/v1/translation')->assertOk();
        $this->actingAsUser($reader, $this->organization)
            ->patchJson('/api/v1/translation', ['translate_into' => 'fr'])
            ->assertForbidden();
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

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }
}
