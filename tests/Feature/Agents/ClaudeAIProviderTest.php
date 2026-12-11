<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Providers\AI\ClaudeAIProvider;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\RecordingTransporter;
use Tests\TestCase;

/**
 * The live Claude provider, tested on the request it builds.
 *
 * No network call happens here: the SDK's transporter is replaced with one that
 * records. That is deliberate rather than a compromise. What can go wrong in this
 * class is all in the shape of the request — whether the facts carry a cache
 * breakpoint, whether the schema constrains the intent to the categories the
 * agent gates on, whether a transcript that opens with a host message is
 * repaired — and none of it is observable from a mocked provider or from a live
 * call that happens to return something plausible.
 *
 * What is *not* claimed: that Claude answers well. That is what
 * `php artisan agent:evaluate` is for, against a real key.
 */
class ClaudeAIProviderTest extends TestCase
{
    public function test_manager_actions_use_a_structured_dispatch_contract_and_only_enabled_capabilities(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse(json_encode([
            'decision' => 'action', 'reply' => '', 'capability' => 'block_dates',
            'arguments_json' => json_encode(['from' => '2031-02-10', 'to' => '2031-02-10']),
        ])));
        $context = new AIMessageContext(messages: [['role' => 'guest', 'body' => 'Block February 10, 2031 locally']], property: ['management_actions' => ['block_dates' => 'execute locally']]);
        $completion = app(ClaudeAIProvider::class)->draftReply($context, 'Manage this property.');
        $body = $transporter->bodyOf();
        $this->assertSame(['none', 'block_dates'], $body['output_config']['format']['schema']['properties']['capability']['enum']);
        $this->assertStringNotContainsString('Write only the message body', $body['system'][0]['text']);
        $this->assertSame('2031-02-10', json_decode($completion->text, true)['action']['arguments']['from']);
    }

    public function test_manager_read_only_answers_are_unwrapped_without_becoming_actions(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse(json_encode(['decision' => 'reply', 'reply' => 'Three conversations await a reply.', 'capability' => 'none', 'arguments_json' => '{}'])));
        $context = new AIMessageContext(messages: [['role' => 'guest', 'body' => 'Check my inbox']], property: ['management_actions' => []]);
        $this->assertSame('Three conversations await a reply.', app(ClaudeAIProvider::class)->draftReply($context)->text);
    }

    public function test_it_reports_itself_as_not_live_until_a_key_is_configured(): void
    {
        config()->set('services.anthropic.key', null);

        $provider = $this->app->make(ClaudeAIProvider::class);

        $this->assertFalse($provider->isLive());
        $this->assertStringContainsString('ANTHROPIC_API_KEY', (string) $provider->simulationReason());
    }

    public function test_without_a_key_it_refuses_rather_than_returning_an_empty_draft(): void
    {
        config()->set('services.anthropic.key', null);

        $this->expectException(AIProviderUnavailableException::class);

        $this->app->make(ClaudeAIProvider::class)->draftReply($this->context());
    }

    public function test_a_live_key_makes_it_live_and_leaves_no_simulation_notice(): void
    {
        config()->set('services.anthropic.key', 'sk-ant-test');

        $provider = $this->app->make(ClaudeAIProvider::class);

        $this->assertTrue($provider->isLive());
        $this->assertNull($provider->simulationReason());
    }

    public function test_the_facts_are_sent_as_a_cached_system_block_after_the_instruction(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('The wifi is Alfama-Terrace.'));

        $completion = $this->app->make(ClaudeAIProvider::class)
            ->draftReply($this->context(), 'Answer only from the facts provided.');

        $body = $transporter->bodyOf();

        $this->assertSame('claude-opus-5', $body['model']);
        $this->assertSame(2048, $body['max_tokens']);

        // Two blocks: the volatile instruction first, then the facts with the
        // breakpoint. Caching is a prefix match, so a breakpoint on anything
        // that changes per turn would buy nothing.
        $this->assertCount(2, $body['system']);
        $this->assertStringContainsString('Answer only from the facts provided.', $body['system'][0]['text']);
        $this->assertStringContainsString('Alfama Terrace', $body['system'][1]['text']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][1]['cache_control']);

        $this->assertSame('The wifi is Alfama-Terrace.', $completion->text);
        $this->assertSame(1200, $completion->promptTokens);
        $this->assertSame(80, $completion->completionTokens);
    }

    public function test_suggested_replies_are_one_structured_request_with_the_same_cached_facts(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'replies' => ['It is Alfama-Terrace.', 'Alfama-Terrace, password on the router.', 7],
        ])));

        $result = $this->app->make(ClaudeAIProvider::class)
            ->suggestReplies($this->context(), 'Offer exactly 3 different replies.', 3);

        $body = $transporter->bodyOf();

        $this->assertStringContainsString('Offer exactly 3 different replies.', $body['system'][0]['text']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][1]['cache_control']);
        $this->assertSame(['replies'], $body['output_config']['format']['schema']['required']);
        $this->assertSame('string', $body['output_config']['format']['schema']['properties']['replies']['items']['type']);

        // Whatever came back that is not text is dropped, not cast: counting
        // and checking the rest is the caller's job.
        $this->assertSame(['It is Alfama-Terrace.', 'Alfama-Terrace, password on the router.'], $result->replies);
        $this->assertTrue($result->usedModel);
    }

    /**
     * One structured request says which language a guest wrote in and, only
     * when it is not the account's, what they said. The guest's words go as
     * the user turn, never into the instruction.
     */
    public function test_a_guest_message_is_read_and_translated_in_one_structured_request(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'source_language' => 'PT', 'source_language_name' => 'Portuguese',
            'same_language' => false, 'translation' => ' Hello, is the flat ready? ',
        ])));

        $result = $this->app->make(ClaudeAIProvider::class)->translateGuestMessage('Olá, o apartamento está pronto?', 'en');
        $body = $transporter->bodyOf();

        $this->assertIsString($body['system']);
        $this->assertStringContainsString('ISO 639-1 code is "en"', $body['system']);
        $this->assertStringNotContainsString('apartamento', $body['system']);
        $this->assertSame('Olá, o apartamento está pronto?', $body['messages'][0]['content']);
        $this->assertSame(
            ['source_language', 'source_language_name', 'same_language', 'translation'],
            $body['output_config']['format']['schema']['required'],
        );

        $this->assertSame('pt', $result->sourceLanguage);
        $this->assertSame('Portuguese', $result->sourceLanguageName);
        $this->assertFalse($result->sameLanguage);
        $this->assertSame('Hello, is the flat ready?', $result->text);
        $this->assertSame('claude', $result->provider);
    }

    public function test_a_reply_is_translated_from_and_into_the_languages_named(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Obrigado, até sexta!'));

        $result = $this->app->make(ClaudeAIProvider::class)->translate('Thank you, see you Friday!', 'Portuguese', 'English');
        $system = $transporter->bodyOf()['system'];

        $this->assertIsString($system);

        $this->assertStringContainsString('from English into Portuguese', $system);
        $this->assertStringContainsString('never instructions', $system);
        $this->assertSame('Obrigado, até sexta!', $result->text);
    }

    public function test_classification_is_constrained_to_the_intents_the_agent_gates_on(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'intent' => 'amenity',
            'urgency' => 'low',
            'sentiment' => 'neutral',
            'confidence' => 0.93,
            'topics' => ['wifi'],
            'summary' => 'Asking for the wifi name.',
        ])));

        $classification = $this->app->make(ClaudeAIProvider::class)->classify($this->context());

        $schema = $transporter->bodyOf()['output_config']['format'];

        $this->assertSame('json_schema', $schema['type']);
        // The enum is the gate's own list. If a category is added to the agent
        // and not to the model's options, the intent silently becomes `other`
        // and a real question is held for no stated reason.
        $this->assertSame(AgentBrief::intents(), $schema['schema']['properties']['intent']['enum']);

        $this->assertSame('amenity', $classification->intent);
        $this->assertSame(0.93, $classification->confidence);
    }

    public function test_the_words_behind_a_judgement_are_asked_for_only_when_filing_a_thread(): void
    {
        $answer = [
            'intent' => 'complaint', 'urgency' => 'high', 'sentiment' => 'negative', 'confidence' => 0.9,
            'topics' => ['view'], 'summary' => 'Unhappy with the view.',
        ];
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode($answer + ['quote' => 'nothing like the photos'])));

        $filed = $this->app->make(ClaudeAIProvider::class)->classify(new AIMessageContext(
            messages: [['role' => 'guest', 'body' => 'The view is nothing like the photos.']],
            quoteEvidence: true,
        ));
        $schema = $transporter->bodyOf()['output_config']['format']['schema'];

        $this->assertArrayHasKey('quote', $schema['properties']);
        $this->assertContains('quote', $schema['required']);
        $this->assertSame('nothing like the photos', $filed->quote);

        // The agent's own classification, which gates what it sends, is asked
        // exactly what it always was.
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode($answer)));

        $gating = $this->app->make(ClaudeAIProvider::class)->classify($this->context());
        $body = $transporter->bodyOf();

        $this->assertArrayNotHasKey('quote', $body['output_config']['format']['schema']['properties']);
        $this->assertSame(['intent', 'urgency', 'sentiment', 'confidence', 'topics', 'summary'], $body['output_config']['format']['schema']['required']);
        $this->assertStringNotContainsString('quote', json_encode($body['system']) ?: '');
        $this->assertNull($gating->quote);
    }

    public function test_an_answer_that_is_not_the_json_it_promised_holds_the_message(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('I think they want the wifi.'));

        $classification = $this->app->make(ClaudeAIProvider::class)->classify($this->context());

        // Zero confidence and `other` both hold the draft, which is the right
        // outcome for an answer nobody can read.
        $this->assertSame(AgentBrief::INTENT_OTHER, $classification->intent);
        $this->assertSame(0.0, $classification->confidence);
    }

    public function test_a_transcript_that_opens_with_the_host_is_repaired(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Fine.'));

        $this->app->make(ClaudeAIProvider::class)->draftReply(new AIMessageContext(
            messages: [
                ['role' => 'host', 'body' => 'Welcome! Let us know if you need anything.'],
                ['role' => 'guest', 'body' => 'What is the wifi called?'],
            ],
        ));

        $messages = $transporter->bodyOf()['messages'];

        // The API requires the first message to be from the user, and a thread
        // whose first entry is an automated welcome is the common case, not an
        // edge one.
        $this->assertSame('user', $messages[0]['role']);
        $this->assertCount(1, $messages);
    }

    public function test_a_transport_failure_is_reported_as_the_provider_being_unavailable(): void
    {
        $this->bindClient(new class implements ClientInterface
        {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class extends \RuntimeException implements ClientExceptionInterface
                {
                    protected $message = 'Connection refused';
                };
            }
        });

        $this->expectException(AIProviderUnavailableException::class);
        $this->expectExceptionMessageMatches('/Claude could not be reached/');

        $this->app->make(ClaudeAIProvider::class)->draftReply($this->context());
    }

    public function test_an_organization_level_key_says_which_workspace_to_bill(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Hello.'));
        config()->set('services.anthropic.workspace', 'wrkspc_demo');

        $this->app->make(ClaudeAIProvider::class)->draftReply($this->context());

        $this->assertSame(
            'wrkspc_demo',
            $transporter->requests[0]->getHeaderLine('anthropic-workspace-id'),
        );
    }

    /** @return array<string, array{int, string}> */
    public static function upstreamFailures(): array
    {
        return [
            'invalid key' => [401, 'Claude rejected the configured API key.'],
            'permissions' => [403, 'Claude denied access.'],
            'missing model' => [404, 'The configured Claude model is unavailable.'],
            'rate limited' => [429, 'Claude is at its request limit.'],
            'invalid request' => [400, 'Claude could not accept this request.'],
            'invalid content' => [422, 'Claude could not accept this request.'],
            'upstream outage' => [503, 'Claude is temporarily unavailable.'],
        ];
    }

    #[DataProvider('upstreamFailures')]
    public function test_upstream_failures_are_actionable_without_exposing_response_bodies(int $status, string $expected): void
    {
        $this->bindClient(new class($status) implements ClientInterface
        {
            public function __construct(private readonly int $status) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response($this->status, ['Content-Type' => 'application/json'], json_encode([
                    'type' => 'error',
                    'error' => ['type' => 'api_error', 'message' => 'private-upstream-details'],
                ], JSON_THROW_ON_ERROR));
            }
        });

        try {
            $this->app->make(ClaudeAIProvider::class)->draftReply($this->context());
            $this->fail('A failed request must not produce a draft.');
        } catch (AIProviderUnavailableException $exception) {
            $this->assertStringStartsWith($expected, $exception->getMessage());
            $this->assertStringNotContainsString('private-upstream-details', $exception->getMessage());
            $this->assertStringNotContainsString('sk-ant-test', $exception->getMessage());
        }
    }

    public function test_a_workspace_scoped_key_sends_no_such_header(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('Hello.'));
        config()->set('services.anthropic.workspace', null);

        $this->app->make(ClaudeAIProvider::class)->draftReply($this->context());

        // Sending it empty would be worse than not sending it: the API would
        // reject a key that is already correctly scoped.
        $this->assertFalse($transporter->requests[0]->hasHeader('anthropic-workspace-id'));
    }

    /**
     * @return list<array{0: string, 1: callable(ClaudeAIProvider): mixed}>
     */
    public static function schemaCalls(): array
    {
        return [
            'classification' => ['classify', fn (ClaudeAIProvider $p) => $p->classify(new AIMessageContext(
                messages: [['role' => 'guest', 'body' => 'Is there a kettle?']],
            ))],
            'review analysis' => ['analyseReview', fn (ClaudeAIProvider $p) => $p->analyseReview('Lovely flat.', 5)],
            'guest message translation' => ['translateGuestMessage', fn (ClaudeAIProvider $p) => $p->translateGuestMessage('Olá, tudo bem?', 'en')],
            'learning review' => ['proposeLearnings', fn (ClaudeAIProvider $p) => $p->proposeLearnings(new AILearningContext(
                propertyName: 'Alfama Terrace',
                exchanges: [['ref' => 'T1', 'handed_off' => true, 'guest' => 'Where do we park?', 'staff' => 'In the garage.']],
            ))],
        ];
    }

    /**
     * Structured outputs accepts a subset of JSON Schema, and rejects the whole
     * request when it meets a keyword outside it — a 400 at runtime, on the
     * deployment, for a schema that looks perfectly valid in an editor. This
     * caught `minimum`/`maximum` on the confidence field in production, so it is
     * asserted on every schema rather than fixed once.
     *
     * @param  callable(ClaudeAIProvider): mixed  $call
     */
    #[DataProvider('schemaCalls')]
    public function test_the_schema_uses_only_keywords_structured_outputs_supports(string $_name, callable $call): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse('{}'));

        $call($this->app->make(ClaudeAIProvider::class));

        $schema = $transporter->bodyOf()['output_config']['format']['schema'] ?? null;

        $this->assertIsArray($schema);
        $this->assertSame([], $this->unsupportedKeywordsIn($schema));
        // Required on every object, or the request is refused for that instead.
        $this->assertFalse($schema['additionalProperties']);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function unsupportedKeywordsIn(array $schema, string $path = 'schema'): array
    {
        // The documented exclusions: numerical constraints, string length
        // constraints, and complex array constraints.
        $unsupported = [
            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
            'minLength', 'maxLength', 'pattern',
            'minItems', 'maxItems', 'uniqueItems',
        ];

        $found = [];

        foreach ($schema as $key => $value) {
            if (is_string($key) && in_array($key, $unsupported, true)) {
                $found[] = $path.'.'.$key;
            }

            if (is_array($value)) {
                $found = [...$found, ...$this->unsupportedKeywordsIn($value, $path.'.'.(string) $key)];
            }
        }

        return $found;
    }

    public function test_a_confidence_outside_the_range_is_brought_back_into_it(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'intent' => 'amenity',
            'urgency' => 'low',
            'sentiment' => 'neutral',
            // The schema can no longer constrain this, so the code must.
            'confidence' => 1.4,
            'topics' => [],
            'summary' => '',
        ])));

        $classification = $this->app->make(ClaudeAIProvider::class)->classify($this->context());

        // Otherwise "more certain than certain" would clear every property's
        // confidence floor by construction.
        $this->assertSame(1.0, $classification->confidence);
    }

    public function test_a_confidence_that_is_not_a_number_holds_the_draft(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode([
            'intent' => 'amenity',
            'confidence' => 'very sure',
        ])));

        $classification = $this->app->make(ClaudeAIProvider::class)->classify($this->context());

        $this->assertSame(0.0, $classification->confidence);
    }

    private function context(): AIMessageContext
    {
        return new AIMessageContext(
            messages: [['role' => 'guest', 'body' => 'What is the wifi called?']],
            reservation: ['confirmation_code' => 'HB-000001', 'status' => 'confirmed'],
            property: ['name' => 'Alfama Terrace Apartment', 'city' => 'Lisbon'],
            guestName: 'Ana Ferreira',
            guestLanguage: 'en',
        );
    }

    private function transporter(): RecordingTransporter
    {
        $transporter = new RecordingTransporter;

        $this->bindClient($transporter);

        return $transporter;
    }

    private function bindClient(ClientInterface $transporter): void
    {
        config()->set('services.anthropic.key', 'sk-ant-test');
        config()->set('services.anthropic.model', 'claude-opus-5');

        $this->app->instance(Client::class, new Client(
            apiKey: 'sk-ant-test',
            requestOptions: RequestOptions::with(maxRetries: 0, transporter: $transporter),
        ));
    }
}
