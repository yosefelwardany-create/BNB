<?php

declare(strict_types=1);

namespace Tests\Feature\PricingAssistant;

use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Integrations\DataObjects\AICompletion;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Pricing\Models\PricingAssistantMessage;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Chatting with the pricing bot: answers grounded in the property's own
 * figures, with or without a language model, and suggestions attached when
 * the person asks what to do.
 */
class PricingBotChatTest extends TestCase
{
    use PricingAssistantFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPricingAssistant();
        $this->bookHistory();
    }

    public function test_without_a_language_model_the_bot_answers_from_the_figures(): void
    {
        $messages = $this->ask('How is it doing?', $this->property->getKey())->assertOk()->json('data.messages');

        $this->assertCount(2, $messages);
        [$question, $reply] = $messages;

        $this->assertSame('user', $question['role']);
        $this->assertNull($question['author']);
        $this->assertSame('How is it doing?', $question['content']);

        $this->assertSame('assistant', $reply['role']);
        $this->assertSame('Pricing bot', $reply['author']);
        $this->assertStringStartsWith("Harbour Flat:\n- Next 30 nights: ", $reply['content']);
        $this->assertStringContainsString('- Last 90 nights: ', $reply['content']);
        $this->assertStringContainsString('100.00 EUR a night on average', $reply['content']);
        $this->assertNull($reply['run_id']);
        $this->assertNull($reply['suggestions']);
        $this->assertMatchesRegularExpression('/^[\x0A\x20-\x7E]*$/', $reply['content'], 'Plain ASCII.');

        $this->assertSame('local', PricingAssistantMessage::query()->where('role', 'assistant')->value('provider'));

        // The thread keeps them, oldest first.
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/chat?property_id='.$this->property->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages.0.content', 'How is it doing?')
            ->assertJsonPath('data.messages.1.author', 'Pricing bot');

        Http::assertNothingSent();
    }

    public function test_asking_what_to_do_attaches_suggestions_that_can_be_accepted(): void
    {
        $reply = $this->ask('What should I do?', $this->property->getKey())->assertOk()->json('data.messages.1');

        $this->assertNotNull($reply['run_id']);
        $this->assertNotEmpty($reply['suggestions']);
        $this->assertFalse($reply['run_expired']);
        $this->assertNotNull($reply['run_expires_at']);
        $this->assertStringStartsWith('Here is what I suggest for Harbour Flat, most important first:', $reply['content']);
        $this->assertStringContainsString('Tick the ones you want and press Accept.', $reply['content']);
        $this->assertStringContainsString($reply['suggestions'][0]['title'], $reply['content']);

        foreach ($reply['suggestions'] as $suggestion) {
            $this->assertSame($this->property->getKey(), $suggestion['property_id']);

            foreach ($suggestion['changes'] as $change) {
                $this->assertArrayNotHasKey('apply', $change);
            }
        }

        $this->assertSame(PricingAssistantRun::SOURCE_CHAT, PricingAssistantRun::query()->findOrFail($reply['run_id'])->source);

        // The suggestions shown in the chat are accepted like any others.
        $gap = collect($reply['suggestions'])->firstWhere('kind', 'gap_night');
        $this->accept(['run_id' => $reply['run_id']], [$gap['id']])->assertCreated();
        $this->assertSame(1, $this->night('2026-03-15')['minimum_nights']);

        // What is needed also comes with the list.
        $needed = $this->ask('What is needed to price better?', $this->property->getKey())->json('data.messages.1');
        $this->assertNotNull($needed['run_id']);
        $this->assertStringContainsString('What would help:', $needed['content']);
        $this->assertStringContainsString('Market and competitor data are not in Habitat', $needed['content']);
    }

    public function test_what_to_change_this_month_is_answered_with_that_months_suggestions(): void
    {
        $reply = $this->ask('What should I change this month?', $this->property->getKey())->assertOk()->json('data.messages.1');

        // The advice leads, for the nights asked about, instead of a list of
        // each night's price.
        $this->assertStringStartsWith('Here is what I suggest for Harbour Flat, 2 to 31 Mar, most important first:', $reply['content']);
        $this->assertStringNotContainsString('100.00 EUR, booked.', $reply['content']);
        $this->assertNotNull($reply['run_id']);
        $this->assertContains('gap_night', array_column($reply['suggestions'], 'kind'));

        // Only what touches March is offered (a setting has no dates).
        foreach ($reply['suggestions'] as $suggestion) {
            if ($suggestion['dates'] !== null) {
                $this->assertTrue($suggestion['dates']['from'] <= '2026-03-31' && $suggestion['dates']['to'] >= '2026-03-02', $suggestion['title']);
            }
        }
    }

    public function test_prices_on_dates_are_answered_night_by_night(): void
    {
        $reply = $this->ask('What are the prices from 12 to 16 Mar?', $this->property->getKey())->json('data.messages.1.content');

        $this->assertStringStartsWith("12 to 16 Mar:\n", $reply);
        $this->assertStringContainsString('- Thu 12 Mar: 100.00 EUR, booked.', $reply);
        $this->assertStringContainsString('- Sun 15 Mar: 100.00 EUR, open, minimum stay 2 nights.', $reply);
        $this->assertStringContainsString('- Mon 16 Mar: 100.00 EUR, booked.', $reply);
    }

    public function test_the_all_properties_chat_answers_for_a_property_it_names(): void
    {
        $this->pricedProperty('Quiet Cottage');

        $overview = $this->ask('How are my properties doing?')->json('data.messages.1.content');
        $this->assertStringStartsWith('How your properties are doing:', $overview);
        $this->assertStringContainsString('- Harbour Flat: next 30 nights', $overview);
        $this->assertStringContainsString('- Quiet Cottage: next 30 nights', $overview);

        $reply = $this->ask('What should I do for the harbour flat?')->json('data.messages.1');
        $this->assertStringStartsWith('Here is what I suggest for Harbour Flat', $reply['content']);
        $this->assertSame([$this->property->getKey()], array_values(array_unique(array_column($reply['suggestions'], 'property_id'))));

        // The all-properties thread is its own; the property's is empty.
        $this->actingAsUser($this->manager, $this->organization)->getJson('/api/v1/pricing/assistant/chat')->assertOk()->assertJsonCount(4, 'data.messages');
        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/chat?property_id='.$this->property->getKey())
            ->assertOk()
            ->assertJsonCount(0, 'data.messages');
    }

    public function test_with_a_language_model_the_wording_is_the_models_grounded_in_the_figures(): void
    {
        $provider = (new ScriptedAIProvider)->reply("Harbour Flat is **well booked** at weekends.\n* Open the gap on Sun 15 Mar.");
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn () => $provider);
        config(['pms.providers.ai' => 'scripted']);

        $this->ask('How is it doing?', $this->property->getKey())->assertOk();
        $reply = $this->ask('What should I do?', $this->property->getKey())->assertOk()->json('data.messages.1');

        // Markdown is taken out; the suggestions are attached all the same.
        $this->assertSame("Harbour Flat is well booked at weekends.\n- Open the gap on Sun 15 Mar.", $reply['content']);
        $this->assertNotNull($reply['run_id']);
        $this->assertNotEmpty($reply['suggestions']);
        $this->assertSame('scripted', PricingAssistantMessage::query()->whereKey($reply['id'])->value('provider'));

        // Told the method and never to invent market data, and given only
        // this property's computed figures and the conversation so far.
        $instruction = $provider->lastInstruction();
        $this->assertStringContainsString('Pricing bot', $instruction);
        $this->assertStringContainsString('Habitat has no market, competitor, event or search data. Never invent such data', $instruction);
        $this->assertStringContainsString('tick the ones they want and press Accept', $instruction);

        /** @var AIMessageContext $context */
        $context = end($provider->seen);
        $this->assertSame('Harbour Flat', $context->property['properties'][0]['name']);
        $this->assertArrayHasKey('occupancy_next_30', $context->property['properties'][0]['metrics']);
        $this->assertTrue($context->property['suggestions_are_attached']);
        $turns = $context->messages;
        $this->assertSame(['role' => 'guest', 'body' => 'What should I do?'], end($turns));
        $this->assertSame('How is it doing?', $turns[0]['body']);
        $this->assertSame('host', $turns[1]['role']);

        Http::assertNothingSent();
    }

    public function test_when_the_language_model_fails_the_bot_still_answers(): void
    {
        $provider = new class extends ScriptedAIProvider
        {
            public function draftReply(AIMessageContext $context, ?string $instruction = null): AICompletion
            {
                throw new AIProviderUnavailableException('The model could not be reached.');
            }
        };
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn () => $provider);
        config(['pms.providers.ai' => 'scripted']);

        $reply = $this->ask('How is it doing?', $this->property->getKey())->assertOk()->json('data.messages.1');

        $this->assertStringContainsString('- Next 30 nights: ', $reply['content']);
        $this->assertSame('local', PricingAssistantMessage::query()->whereKey($reply['id'])->value('provider'));
    }

    public function test_a_model_that_is_not_live_is_not_asked(): void
    {
        $provider = (new ScriptedAIProvider)->notLive();
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn () => $provider);
        config(['pms.providers.ai' => 'scripted']);

        $reply = $this->ask('How is it doing?', $this->property->getKey())->json('data.messages.1');

        $this->assertSame([], $provider->seen);
        $this->assertStringContainsString('- Next 30 nights: ', $reply['content']);
    }

    public function test_threads_are_personal_and_can_be_cleared(): void
    {
        $this->ask('How is it doing?', $this->property->getKey());

        $colleague = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($colleague, $this->organization)
            ->getJson('/api/v1/pricing/assistant/chat?property_id='.$this->property->getKey())
            ->assertOk()
            ->assertJsonCount(0, 'data.messages');

        $this->actingAsUser($this->manager, $this->organization)
            ->deleteJson('/api/v1/pricing/assistant/chat?property_id='.$this->property->getKey())
            ->assertOk()
            ->assertJsonPath('data.messages', []);

        $this->actingAsUser($this->manager, $this->organization)
            ->getJson('/api/v1/pricing/assistant/chat?property_id='.$this->property->getKey())
            ->assertOk()
            ->assertJsonCount(0, 'data.messages');

        // Another organization's property reads as not found.
        $other = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        [$theirs] = $this->pricedProperty('Elsewhere', 2, $other);
        $this->ask('How is it doing?', $theirs->getKey())->assertNotFound();

        $this->ask('', $this->property->getKey())->assertStatus(422)->assertJsonValidationErrors('message');
    }

    private function ask(string $message, ?string $propertyId = null): TestResponse
    {
        return $this->actingAsUser($this->manager, $this->organization)
            ->postJson('/api/v1/pricing/assistant/chat', ['message' => $message, 'property_id' => $propertyId]);
    }
}
