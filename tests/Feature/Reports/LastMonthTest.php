<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Reports\DataObjects\ReportParameters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** "Last month", asked on a day that month does not have. */
class LastMonthTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function days(): array
    {
        return [
            'the 31st, after a month of 30 days' => ['2026-12-31', '2026-11-01', '2026-11-30'],
            'the end of March' => ['2027-03-30', '2027-02-01', '2027-02-28'],
            'the new year' => ['2027-01-01', '2026-12-01', '2026-12-31'],
            'an ordinary day' => ['2026-12-15', '2026-11-01', '2026-11-30'],
        ];
    }

    #[DataProvider('days')]
    public function test_it_is_the_calendar_month_before_this_one(string $today, string $from, string $to): void
    {
        $this->travelTo(CarbonImmutable::parse($today.' 10:00'));

        $report = ReportParameters::fromArray(['period' => 'last_month']);
        $this->assertSame([$from, $to], [$report->from->toDateString(), $report->to->toDateString()]);

        Artisan::call('owner-statements:generate-due');
        $this->assertStringContainsString("Owner statements for {$from} to {$to}", Artisan::output());
    }

    public function test_a_named_month_is_that_month_on_any_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 10:00'));

        Artisan::call('owner-statements:generate-due', ['--period' => '2026-11']);
        $this->assertStringContainsString('Owner statements for 2026-11-01 to 2026-11-30', Artisan::output());
    }
}
