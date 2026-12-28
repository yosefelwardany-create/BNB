<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\Providers\AI\ClaudeAIProvider;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;
use App\Domain\Integrations\Providers\AI\NullAIProvider;
use Tests\Support\RecordingTransporter;
use Tests\TestCase;

/**
 * What Claude is sent about a photo check, recorded rather than sent, and
 * what each kind of answer becomes.
 */
class ClaudePhotoComparisonTest extends TestCase
{
    private RecordingTransporter $transporter;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.anthropic.key', 'sk-ant-test');
        config()->set('services.anthropic.model', 'guest-model');
        config()->set('services.anthropic.inspection_model', 'inspection-model');
        $this->transporter = new RecordingTransporter;
        $this->app->instance(Client::class, new Client(
            apiKey: 'sk-ant-test',
            requestOptions: RequestOptions::with(maxRetries: 0, transporter: $this->transporter),
        ));
    }

    public function test_both_photos_go_in_order_to_the_inspection_model(): void
    {
        $this->answer(['comparable' => 'ok', 'summary' => 'Crumbs left.', 'confidence' => 0.9, 'findings' => [
            ['kind' => 'cleanliness', 'severity' => 'minor', 'note' => 'Crumbs', 'fix' => 'Wipe it', 'location' => ''],
        ]]);

        $verdict = app(ClaudeAIProvider::class)->comparePhotos($this->comparison(AIPhotoComparison::CLEANING, ['Chipped tile (left)']));
        $body = $this->transporter->bodyOf();

        $this->assertSame('inspection-model', $body['model']);
        $this->assertSame('medium', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertGreaterThan(4000, $body['max_tokens']);
        $content = $body['messages'][0]['content'];
        $this->assertSame(['text', 'image', 'text', 'image', 'text'], array_column($content, 'type'));
        $this->assertSame([base64_encode('BEFORE'), base64_encode('NOW')], [$content[1]['source']['data'], $content[3]['source']['data']]);
        $this->assertSame('image/jpeg', $content[1]['source']['media_type']);
        $this->assertStringContainsString("Room: Kitchen\nAngle: From the door\nPay attention to: The hob\nAlready recorded, do not report again: Chipped tile (left)", $content[4]['text']);
        $this->assertStringContainsString('You check cleaning', json_encode($body['system']));

        $this->assertTrue($verdict->checked);
        $this->assertSame([['kind' => 'cleanliness', 'severity' => 'minor', 'note' => 'Crumbs', 'fix' => 'Wipe it', 'location' => null]], $verdict->findings);
        $this->assertSame(['claude', 'inspection-model', 0.9], [$verdict->provider, $verdict->model, $verdict->confidence]);
    }

    public function test_a_checkout_is_asked_about_damage_only(): void
    {
        $this->answer(['comparable' => 'ok', 'summary' => 'Nothing new.', 'confidence' => 0.9, 'findings' => []]);
        app(ClaudeAIProvider::class)->comparePhotos($this->comparison(AIPhotoComparison::CHECKOUT));
        $body = $this->transporter->bodyOf();

        $this->assertStringContainsString('guest damage', json_encode($body['system']));
        $this->assertSame(['damage', 'missing'], $body['output_config']['format']['schema']['properties']['findings']['items']['properties']['kind']['enum']);
        $this->assertSame('BEFORE the guest stayed:', $body['messages'][0]['content'][0]['text']);
    }

    /** An unfinished or refused answer is never "nothing wrong". */
    public function test_an_incomplete_answer_is_not_a_check(): void
    {
        foreach (['refusal', 'max_tokens', 'schema_enforcement_failed'] as $reason) {
            $this->transporter->willAnswer([...$this->transporter->textResponse('{"comparable":"ok","findings":[],"summary":"","confidence":1}'), 'stop_reason' => $reason]);
            $this->assertFalse(app(ClaudeAIProvider::class)->comparePhotos($this->comparison())->checked, $reason);
        }

        $this->transporter->willAnswer($this->transporter->textResponse('Looks good to me!'));
        $this->assertFalse(app(ClaudeAIProvider::class)->comparePhotos($this->comparison())->checked);
    }

    public function test_a_provider_that_cannot_see_says_so(): void
    {
        foreach ([EchoAIProvider::class, NullAIProvider::class] as $provider) {
            $verdict = app($provider)->comparePhotos($this->comparison());
            $this->assertFalse($verdict->checked);
            $this->assertStringContainsString('not checked', (string) $verdict->note);
        }
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): void
    {
        $this->transporter->willAnswer($this->transporter->textResponse((string) json_encode($answer)));
    }

    /** @param list<string> $known */
    private function comparison(string $purpose = AIPhotoComparison::CLEANING, array $known = []): AIPhotoComparison
    {
        return new AIPhotoComparison($purpose, 'BEFORE', 'NOW', 'Kitchen', 'From the door', 'The hob', $known);
    }
}
