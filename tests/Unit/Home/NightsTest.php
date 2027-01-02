<?php

declare(strict_types=1);

namespace Tests\Unit\Home;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Support\Nights;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Nights taken off sale have to be the nights that were said: the year kept,
 * the end not cut short, and anything that could mean other nights asked
 * about. Read on Saturday 2 January 2027.
 */
class NightsTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function said(): array
    {
        return [
            'a stretch in one month' => ['Block 12 to 15 March', '2027-03-12', '2027-03-15'],
            'with a dash' => ['Block 12-15 March', '2027-03-12', '2027-03-15'],
            'month first' => ['Block March 12 to 15', '2027-03-12', '2027-03-15'],
            'two months' => ['Block 30 March to 2 April', '2027-03-30', '2027-04-02'],
            'longer than two months' => ['Block 1 March to 30 June', '2027-03-01', '2027-06-30'],
            'a year of its own' => ['Block 12 to 15 March 2028', '2028-03-12', '2028-03-15'],
            'a year of its own, month first' => ['Block March 12 to 15, 2028', '2028-03-12', '2028-03-15'],
            'over new year' => ['Block 28 December to 5 January', '2027-12-28', '2028-01-05'],
            'over new year, year said' => ['Block 28 December to 5 January 2029', '2028-12-28', '2029-01-05'],
            'one night' => ['Block 3 January', '2027-01-03', '2027-01-03'],
            'a day already past comes round next year' => ['Block 1 January', '2028-01-01', '2028-01-01'],
            'a year already past stays past' => ['Block 12 to 15 March 2026', '2026-03-12', '2026-03-15'],
            'from now' => ['Block until 15 January', '2027-01-02', '2027-01-15'],
            'from tonight' => ['Block from tonight to 5 January', '2027-01-02', '2027-01-05'],
            'from tomorrow' => ['Block tomorrow until 5 January', '2027-01-03', '2027-01-05'],
            'between' => ['Block between 3 March and 7 March', '2027-03-03', '2027-03-07'],
            'as the calendar writes them' => ['Block 2027-03-03 to 2027-03-07', '2027-03-03', '2027-03-07'],
            'a count of nights' => ['Block the next 90 nights', '2027-01-02', '2027-04-01'],
            'tonight' => ['Block tonight', '2027-01-02', '2027-01-02'],
            'the weekend' => ['Block next weekend', '2027-01-08', '2027-01-09'],
            'a whole month' => ['Block in February', '2027-02-01', '2027-02-28'],
        ];
    }

    #[DataProvider('said')]
    public function test_the_nights_are_the_ones_that_were_said(string $text, string $from, string $to): void
    {
        $this->assertSame(['from' => $from, 'to' => $to], Nights::find($text, CarbonImmutable::parse('2027-01-02 09:00', 'Europe/Lisbon')));
    }

    public function test_what_could_mean_other_nights_is_asked_about(): void
    {
        $today = CarbonImmutable::parse('2027-01-02', 'Europe/Lisbon');

        foreach ([
            'Block 3 March and 7 March' => 'one stretch',
            'Block 3 March, 7 March and 10 March' => 'more than two dates',
            'Block from 3 March' => 'until when',
            'Block 30 February' => 'not in the calendar',
            'Block 7 March 2028 to 3 March 2028' => 'ends before it starts',
        ] as $text => $says) {
            $answer = Nights::find($text, $today);
            $this->assertInstanceOf(HomeAnswer::class, $answer, $text);
            $this->assertStringContainsString($says, $answer->body, $text);
        }

        $this->assertNull(Nights::find('Block the calendar', $today));
    }
}
