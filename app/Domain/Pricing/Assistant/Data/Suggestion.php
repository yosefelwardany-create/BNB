<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant\Data;

/**
 * One thing the pricing bot suggests, exactly as accepting it would apply it.
 *
 * Each change is stored with what applying needs: the listing, and the
 * amounts in minor units (`apply`). {@see toArray()} is the API's shape,
 * which shows money in major units and leaves `apply` out.
 *
 * A change is one of:
 *  - `nightly_price`: a night's manual price, `from` the price now (what a
 *    guest pays) and `to` the new one;
 *  - `min_stay`: the minimum stay for arrivals on a night;
 *  - `setting`: one of the property's pricing settings, by key.
 */
final class Suggestion
{
    public const NIGHT_PRICE = 'night_price';

    public const WEEKEND_ADJUSTMENT = 'weekend_adjustment';

    public const LAST_MINUTE_DISCOUNT = 'last_minute_discount';

    public const FAR_OUT_PREMIUM = 'far_out_premium';

    public const MIN_STAY = 'min_stay';

    public const GAP_NIGHT = 'gap_night';

    public const SETTING = 'setting';

    /**
     * @param  list<array<string, mixed>>  $changes  Each with its `apply` part.
     * @param  array{from: string, to: string}|null  $dates
     */
    public function __construct(
        public readonly string $id,
        public readonly string $propertyId,
        public readonly string $propertyName,
        public readonly string $currency,
        public readonly string $kind,
        public readonly string $title,
        public readonly string $reason,
        public readonly ?array $dates,
        public readonly array $changes,
        public readonly ?SuggestionEffect $effect,
        public readonly ?string $dataMissing,
        /** How much it matters, for ordering: higher first. */
        public readonly float $score = 0.0,
        public readonly int $priority = 0,
    ) {}

    /**
     * Whether it touches any of these nights (both ends included). A setting
     * has no nights of its own, so it belongs to any period.
     *
     * @param  array{from: string, to: string}  $dates
     */
    public function overlaps(array $dates): bool
    {
        return $this->dates === null
            || ($this->dates['from'] <= $dates['to'] && $this->dates['to'] >= $dates['from']);
    }

    public function withPriority(int $priority): self
    {
        return new self(
            $this->id, $this->propertyId, $this->propertyName, $this->currency, $this->kind,
            $this->title, $this->reason, $this->dates, $this->changes, $this->effect,
            $this->dataMissing, $this->score, $priority,
        );
    }

    /**
     * As stored with its run: the API's shape plus what applying needs.
     *
     * @return array<string, mixed>
     */
    public function toStored(): array
    {
        return [
            'id' => $this->id,
            'property_id' => $this->propertyId,
            'property_name' => $this->propertyName,
            'currency' => $this->currency,
            'kind' => $this->kind,
            'title' => $this->title,
            'reason' => $this->reason,
            'dates' => $this->dates,
            'changes' => $this->changes,
            'effect' => $this->effect?->toArray(),
            'data_missing' => $this->dataMissing,
            'priority' => $this->priority,
            'score' => round($this->score, 4),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return self::present($this->toStored());
    }

    /**
     * A stored suggestion as the API shows it.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function present(array $stored): array
    {
        $shown = $stored;
        unset($shown['score']);

        $shown['changes'] = array_map(function (array $change): array {
            unset($change['apply']);

            return $change;
        }, array_values((array) ($stored['changes'] ?? [])));

        return $shown;
    }
}
