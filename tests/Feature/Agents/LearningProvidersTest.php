<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Providers\AI\ClaudeAIProvider;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Integrations\Providers\AI\HttpBotAIProvider;
use App\Domain\Integrations\Providers\AI\NullAIProvider;
use App\Domain\Integrations\Support\StaffAnswerPatterns;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordingTransporter;
use Tests\TestCase;

/**
 * What each AI provider does when asked what a property should learn, and the
 * two plain-PHP pieces under it: the redactor and the local pattern notes.
 *
 * Every provider is honest about whether a model was involved: Echo and the
 * property's own bot answer with local pattern notes and say so, Null declines,
 * and Claude is tested on the request it builds, never over the network.
 */
class LearningProvidersTest extends TestCase
{
    public function test_echo_offers_deterministic_pattern_notes_and_says_no_model_was_used(): void
    {
        $context = $this->context();

        $first = app(EchoAIProvider::class)->proposeLearnings($context);
        $second = app(EchoAIProvider::class)->proposeLearnings($context);

        $this->assertFalse($first->usedModel);
        $this->assertNotNull($first->note);
        $this->assertEquals($first->suggestions, $second->suggestions);
        $this->assertSame(['Guests ask about parking', 'Guests ask about wifi'], array_map(fn ($s) => $s->topic, $first->suggestions));

        $parking = $first->suggestions[0];
        $this->assertSame('pattern_note', $parking->kind);
        $this->assertSame(['T1', 'T3'], $parking->threadRefs);
        // The handed-off answer is the one quoted, greeting and sign-off gone.
        $this->assertSame('Guests ask about parking. Staff answered: The garage under the building, space 12. No charge.', $parking->content);
        $this->assertStringContainsString('2 conversations', $parking->summary);
        $this->assertStringContainsString('1 after the agent handed over', $parking->summary);
        $this->assertSame(StaffAnswerPatterns::CONFIDENCE, $parking->confidence);
    }

    public function test_a_question_with_no_recognisable_topic_is_left_alone(): void
    {
        $context = new AILearningContext('Alfama Terrace', [
            ['ref' => 'T1', 'handed_off' => true, 'guest' => 'Is the sofa in the photos still there?', 'staff' => 'Yes, it is.'],
        ]);

        $this->assertSame([], StaffAnswerPatterns::suggest($context));
    }

    public function test_null_declines_rather_than_inventing_anything(): void
    {
        $this->expectException(AIProviderUnavailableException::class);

        app(NullAIProvider::class)->proposeLearnings($this->context());
    }

    public function test_the_propertys_own_bot_is_never_asked_to_review_threads(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $result = app(HttpBotAIProvider::class)->proposeLearnings($this->context());

        Http::assertNothingSent();
        $this->assertFalse($result->usedModel);
        $this->assertStringContainsString('not asked to review threads', (string) $result->note);
        $this->assertCount(2, $result->suggestions);
    }

    public function test_claude_is_asked_with_a_schema_that_names_only_the_threads_it_was_shown(): void
    {
        $transporter = $this->transporter();
        $transporter->willAnswer($transporter->textResponse((string) json_encode(['suggestions' => [[
            'kind' => 'new_entry',
            'topic' => 'Parking',
            'content' => 'Garage under the building, space 12.',
            'summary' => 'Staff explained where to park.',
            'confidence' => 1.7,
            'thread_refs' => ['T1', 'T3'],
        ]]])));

        $result = app(ClaudeAIProvider::class)->proposeLearnings($this->context());

        $body = $transporter->bodyOf();
        $schema = $body['output_config']['format']['schema'];
        $item = $schema['properties']['suggestions']['items'];
        $this->assertSame(['new_entry', 'change_entry', 'pattern_note'], $item['properties']['kind']['enum']);
        $this->assertSame(['T1', 'T2', 'T3'], $item['properties']['thread_refs']['items']['enum']);
        $this->assertFalse($item['additionalProperties']);
        $this->assertStringContainsString('door code', is_string($body['system']) ? $body['system'] : json_encode($body['system']));
        $this->assertStringContainsString('"knowledge_base"', $body['messages'][0]['content']);

        $this->assertTrue($result->usedModel);
        $this->assertSame('claude-opus-5', $result->model);
        $this->assertCount(1, $result->suggestions);
        // More certain than certain is brought back into range.
        $this->assertSame(1.0, $result->suggestions[0]->confidence);
        $this->assertSame(['T1', 'T3'], $result->suggestions[0]->threadRefs);
    }

    public function test_claude_without_a_key_declines(): void
    {
        config()->set('services.anthropic.key', null);

        $this->expectException(AIProviderUnavailableException::class);

        app(ClaudeAIProvider::class)->proposeLearnings($this->context());
    }

    public function test_the_redactor_takes_out_names_contact_details_codes_and_keyed_links(): void
    {
        $redactor = new LearningRedactor(['Delicia Moreau', 'Delicia', 'Moreau'], ['HB-000001']);

        $scrubbed = $redactor->scrub(
            'Delicia Moreau (delicia@example.test, +1 416 555 0199) booked HB-000001 and HMQX12345. '
            .'The key box code is 4512, wifi password: casa-azul, gate code 9981. '
            .'Portal https://example.test/g/abcdefghijklmnopqrstuvwxyz and https://example.test/p?token=x. '
            .'Check-in from 2026-12-14, the code of conduct is on https://example.test/house-rules.',
        );

        foreach (['Delicia', 'Moreau', 'delicia@', '555 0199', 'HB-000001', 'HMQX12345', '4512', 'casa-azul', '9981', 'abcdefghij', 'token=x'] as $gone) {
            $this->assertStringNotContainsString($gone, $scrubbed);
        }

        // What is not personal stays.
        $this->assertStringContainsString('the guest', $scrubbed);
        $this->assertStringContainsString('2026-12-14', $scrubbed);
        $this->assertStringContainsString('code of conduct', $scrubbed);
        $this->assertStringContainsString('https://example.test/house-rules', $scrubbed);
    }

    private function context(): AILearningContext
    {
        return new AILearningContext('Alfama Terrace', [
            ['ref' => 'T1', 'handed_off' => false, 'guest' => 'Is there parking nearby?', 'staff' => 'Street parking only, sorry.'],
            ['ref' => 'T2', 'handed_off' => false, 'guest' => 'What is the wifi network called?', 'staff' => 'It is on the fridge.'],
            ['ref' => 'T3', 'handed_off' => true, 'guest' => 'Where can we park the car?', 'staff' => "Hi there,\nThe garage under the building, space 12. No charge.\nBest regards,\nThe host"],
        ], [['topic' => 'Wifi', 'content' => 'Network name on the fridge.']]);
    }

    private function transporter(): RecordingTransporter
    {
        $transporter = new RecordingTransporter;

        config()->set('services.anthropic.key', 'sk-ant-test');
        config()->set('services.anthropic.model', 'claude-opus-5');

        $this->app->instance(Client::class, new Client(
            apiKey: 'sk-ant-test',
            requestOptions: RequestOptions::with(maxRetries: 0, transporter: $transporter),
        ));

        return $transporter;
    }
}
