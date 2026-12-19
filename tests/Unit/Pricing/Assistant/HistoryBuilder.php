<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\FutureNight;
use App\Domain\Pricing\Assistant\Data\PastNight;
use App\Domain\Pricing\Assistant\Data\PropertyHistory;
use App\Domain\Pricing\Assistant\Data\Stay;
use Carbon\CarbonImmutable;

/**
 * Hand-built property histories for the pricing bot's algorithm: one
 * whole flat, a price on every night, bookings placed by hand.
 */
final class HistoryBuilder
{
    private int $price = 10000;

    private ?int $weekendPrice = null;

    private ?int $floor = null;

    private int $minStay = 1;

    private string $mode = 'off';

    /** @var array<string, array<string, mixed>> */
    private array $strategies = [];

    /** @var list<Stay> */
    private array $stays = [];

    /** @var array<string, int> */
    private array $rates = [];

    /** @var array<string, true> */
    private array $blocked = [];

    /** @var array<string, array{0: int, 1: bool}> */
    private array $manualPrices = [];

    /** @var array<string, array{0: int, 1: bool}> */
    private array $minStays = [];

    /** @var list<array{kind: string, name: string, window_days: int|null}> */
    private array $rules = [];

    private function __construct(
        private readonly CarbonImmutable $today,
        private readonly string $id,
        private readonly string $name,
    ) {}

    public static function on(string $today, string $id = 'prop-a', string $name = 'Test Flat'): self
    {
        return new self(CarbonImmutable::parse($today), $id, $name);
    }

    public function price(int $minor, ?int $weekend = null): self
    {
        $this->price = $minor;
        $this->weekendPrice = $weekend;

        return $this;
    }

    public function floor(?int $minor): self
    {
        $this->floor = $minor;

        return $this;
    }

    public function minStay(int $nights): self
    {
        $this->minStay = $nights;

        return $this;
    }

    /**
     * @param  array<string, array<string, mixed>>  $strategies
     */
    public function mode(string $mode, array $strategies = []): self
    {
        $this->mode = $mode;
        $this->strategies = $strategies;

        return $this;
    }

    /** A stay arriving `$checkIn`, booked `$lead` days before (null: unknown). */
    public function stay(string $checkIn, int $nights, ?int $lead, ?int $rate = null): self
    {
        $arrival = CarbonImmutable::parse($checkIn);
        $stay = new Stay(
            $arrival->toDateString(),
            $arrival->addDays($nights)->toDateString(),
            $lead === null ? null : $arrival->subDays($lead)->toDateString(),
        );
        $this->stays[] = $stay;

        foreach ($stay->nightDates() as $night) {
            $this->rates[$night] = $rate ?? $this->priceOn($night);
        }

        return $this;
    }

    /** A stay `$offset` nights from today. */
    public function stayAhead(int $offset, int $nights, int $lead = 20): self
    {
        $checkIn = $this->today->addDays($offset);
        $lead = min($lead, $offset + max(0, $lead - $offset));

        return $this->stay($checkIn->toDateString(), $nights, $lead);
    }

    /**
     * Fill the past year: each night is booked when `$booked` says so, as a
     * one-night stay booked `$lead` days ahead (or `$lead` is a callable).
     *
     * @param  callable(CarbonImmutable): bool  $booked
     * @param  int|callable(CarbonImmutable): int  $lead
     */
    public function pastYear(callable $booked, int|callable $lead = 20, int $days = 365): self
    {
        for ($day = $this->today->subDays($days); $day->lessThan($this->today); $day = $day->addDay()) {
            if ($booked($day)) {
                $this->stay($day->toDateString(), 1, is_int($lead) ? $lead : $lead($day));
            }
        }

        return $this;
    }

    public function block(int $offset): self
    {
        $this->blocked[$this->today->addDays($offset)->toDateString()] = true;

        return $this;
    }

    public function manualPrice(int $offset, int $minor, bool $byAssistant = false): self
    {
        $this->manualPrices[$this->today->addDays($offset)->toDateString()] = [$minor, $byAssistant];

        return $this;
    }

    public function rule(string $kind, string $name, ?int $windowDays = null): self
    {
        $this->rules[] = ['kind' => $kind, 'name' => $name, 'window_days' => $windowDays];

        return $this;
    }

    public function minStayOn(int $offset, int $nights, bool $byAssistant = false): self
    {
        $this->minStays[$this->today->addDays($offset)->toDateString()] = [$nights, $byAssistant];

        return $this;
    }

    public function build(int $ahead = 120, int $back = 365): PropertyHistory
    {
        $sold = [];

        foreach ($this->stays as $stay) {
            foreach ($stay->nightDates() as $night) {
                $sold[$night] = true;
            }
        }

        $past = [];

        for ($day = $this->today->subDays($back); $day->lessThan($this->today); $day = $day->addDay()) {
            $date = $day->toDateString();
            $isSold = isset($sold[$date]);
            $past[] = new PastNight($date, $isSold ? 1 : 0, $isSold ? 0 : 1, $isSold ? ($this->rates[$date] ?? $this->price) : 0);
        }

        $future = [];

        for ($i = 0; $i < $ahead; $i++) {
            $date = $this->today->addDays($i)->toDateString();
            $isSold = isset($sold[$date]);
            $isBlocked = isset($this->blocked[$date]);
            [$manual, $manualByBot] = $this->manualPrices[$date] ?? [null, false];
            [$minStay, $minStayByBot] = $this->minStays[$date] ?? [null, false];
            $price = $this->priceOn($date);

            if ($this->floor !== null) {
                $price = max($price, $this->floor);
            }

            $future[] = new FutureNight(
                date: $date,
                price: $manual ?? $price,
                sold: $isSold ? 1 : 0,
                open: $isSold || $isBlocked ? 0 : 1,
                override: $manual,
                minStay: $minStay ?? $this->minStay,
                minStayOverride: $minStay,
                priceSetByAssistant: $manualByBot,
                minStaySetByAssistant: $minStayByBot,
                usualPrice: $manual !== null && $manualByBot ? $price : null,
            );
        }

        return new PropertyHistory(
            propertyId: $this->id,
            propertyName: $this->name,
            currency: 'EUR',
            today: $this->today,
            listingId: 'listing-'.$this->id,
            mode: $this->mode,
            floor: $this->floor,
            strategies: $this->strategies,
            defaultMinStay: $this->minStay,
            past: $past,
            stays: $this->stays,
            future: $future,
            rules: $this->rules,
        );
    }

    private function priceOn(string $date): int
    {
        $dow = (int) CarbonImmutable::parse($date)->dayOfWeek;

        return in_array($dow, [5, 6], true) && $this->weekendPrice !== null ? $this->weekendPrice : $this->price;
    }
}
