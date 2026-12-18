<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing\Assistant;

use App\Domain\Pricing\Assistant\DatePhrases;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The dates the pricing bot reads out of a question.
 */
class DatePhrasesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array{from: string, to: string}|null}>
     */
    public static function questions(): array
    {
        return [
            'tonight' => ['What is the price tonight?', '2026-03-02', ['from' => '2026-03-02', 'to' => '2026-03-02']],
            'tomorrow' => ['and tomorrow?', '2026-03-02', ['from' => '2026-03-03', 'to' => '2026-03-03']],
            'next weekend on a Monday is the coming one' => ['Prices next weekend?', '2026-03-02', ['from' => '2026-03-06', 'to' => '2026-03-07']],
            'next weekend on a Saturday is the one after' => ['Prices next weekend?', '2026-03-07', ['from' => '2026-03-13', 'to' => '2026-03-14']],
            'this weekend on a Saturday' => ['How is this weekend?', '2026-03-07', ['from' => '2026-03-07', 'to' => '2026-03-07']],
            'a day and month' => ['What about 12 March?', '2026-03-02', ['from' => '2026-03-12', 'to' => '2026-03-12']],
            'a range in a month' => ['prices from 12 to 16 Mar', '2026-03-02', ['from' => '2026-03-12', 'to' => '2026-03-16']],
            'month first' => ['Jan 12 to 15', '2026-03-02', ['from' => '2027-01-12', 'to' => '2027-01-15']],
            'an ISO date' => ['2026-04-01 please', '2026-03-02', ['from' => '2026-04-01', 'to' => '2026-04-01']],
            'a whole month' => ['What should I do in August?', '2026-03-02', ['from' => '2026-08-01', 'to' => '2026-08-31']],
            'the next days' => ['the next 7 days', '2026-03-02', ['from' => '2026-03-02', 'to' => '2026-03-08']],
            'christmas' => ['Christmas prices', '2026-03-02', ['from' => '2026-12-24', 'to' => '2026-12-26']],
            'no dates' => ['How is it doing?', '2026-03-02', null],
            'not a month' => ['Is the market data in?', '2026-03-02', null],
        ];
    }

    /**
     * @param  array{from: string, to: string}|null  $expected
     */
    #[DataProvider('questions')]
    public function test_dates_in_a_question(string $question, string $today, ?array $expected): void
    {
        $this->assertSame($expected, DatePhrases::find($question, CarbonImmutable::parse($today)));
    }
}
