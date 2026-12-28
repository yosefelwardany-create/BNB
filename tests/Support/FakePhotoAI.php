<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Integrations\DataObjects\AIPhotoComparison;
use App\Domain\Integrations\DataObjects\AIPhotoVerdict;
use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Domain\Integrations\Providers\AI\EchoAIProvider;

/**
 * An AI that says what the test tells it to, and remembers what it was asked.
 * With nothing queued it finds nothing wrong.
 */
class FakePhotoAI extends EchoAIProvider
{
    /** @var list<AIPhotoComparison> */
    public array $asked = [];

    /** @var list<AIPhotoVerdict|AIProviderUnavailableException> */
    private array $answers = [];

    public function willSay(AIPhotoVerdict|AIProviderUnavailableException ...$answers): self
    {
        array_push($this->answers, ...$answers);

        return $this;
    }

    public function comparePhotos(AIPhotoComparison $comparison): AIPhotoVerdict
    {
        $this->asked[] = $comparison;
        $answer = array_shift($this->answers) ?? self::clean();

        if ($answer instanceof AIProviderUnavailableException) {
            throw $answer;
        }

        return $answer;
    }

    public static function clean(float $confidence = 0.95): AIPhotoVerdict
    {
        return new AIPhotoVerdict(checked: true, summary: 'Matches the standard.', confidence: $confidence, provider: 'fake');
    }

    public static function retake(string $why): AIPhotoVerdict
    {
        return new AIPhotoVerdict(checked: true, comparable: $why, confidence: 0.9, provider: 'fake');
    }

    /** @param array{0: string, 1: string, 2?: string|null} ...$findings kind, note, fix */
    public static function found(array ...$findings): AIPhotoVerdict
    {
        return new AIPhotoVerdict(checked: true, summary: 'Not quite there.', findings: array_map(static fn (array $finding): array => [
            'kind' => $finding[0],
            'severity' => 'moderate',
            'note' => $finding[1],
            'fix' => $finding[2] ?? null,
            'location' => 'by the window',
        ], $findings), confidence: 0.9, provider: 'fake');
    }
}
