<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\PropertyInsight;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The pricing bot's reading of the properties a person may see: insights,
 * and runs of suggestions stored exactly as shown so that Accept applies
 * what was on the screen.
 */
final class PricingAssistant
{
    /** At most this many properties in one reading. */
    public const MAX_PROPERTIES = 100;

    public function __construct(
        private readonly HistoryReader $reader,
        private readonly PricingAlgorithm $algorithm,
        private readonly AccessControl $access,
    ) {}

    /**
     * The properties a person may see, not archived, by name; only the
     * given ones when ids are passed.
     *
     * @param  list<string>|null  $ids
     * @return Collection<int, Property>
     */
    public function properties(User $user, ?array $ids = null): Collection
    {
        $restricted = $this->access->restrictedPropertyIds($user);

        return Property::query()
            ->when($restricted !== null, fn ($query) => $query->whereIn('id', $restricted))
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->limit(self::MAX_PROPERTIES)
            ->get();
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @return list<PropertyAnalysis>
     */
    public function analyse(Collection $properties, int $horizon = PricingAlgorithm::DEFAULT_HORIZON): array
    {
        $horizon = max(1, min($horizon, PricingAlgorithm::MAX_HORIZON));

        return $properties
            ->map(fn (Property $property): PropertyAnalysis => $this->algorithm->analyse($this->reader->read($property, $horizon), $horizon))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Property>  $properties
     * @return list<PropertyInsight>
     */
    public function insights(Collection $properties): array
    {
        return array_map(fn (PropertyAnalysis $analysis): PropertyInsight => $analysis->insight, $this->analyse($properties));
    }

    /**
     * Store a run of suggestions from analyses already made: with dates,
     * only those for these nights (and the settings).
     *
     * @param  list<PropertyAnalysis>  $analyses
     * @param  array{from: string, to: string}|null  $dates
     * @return array{run: PricingAssistantRun, suggestions: list<Suggestion>, notes: list<string>}
     */
    public function store(User $user, array $analyses, int $horizon, string $source = PricingAssistantRun::SOURCE_SUGGESTIONS, ?array $dates = null): array
    {
        ['suggestions' => $suggestions, 'notes' => $notes] = $this->algorithm->combine($analyses, $dates);
        $now = CarbonImmutable::now();

        $run = PricingAssistantRun::query()->create([
            'user_id' => $user->getKey(),
            'property_ids' => array_map(fn (PropertyAnalysis $analysis): string => $analysis->history->propertyId, $analyses),
            'horizon_days' => $horizon,
            'source' => $source,
            'suggestions' => array_map(fn (Suggestion $suggestion): array => $suggestion->toStored(), $suggestions),
            'notes' => $notes,
            'generated_at' => $now,
            'expires_at' => $now->addHours(PricingAssistantRun::LIFETIME_HOURS),
        ]);

        return ['run' => $run, 'suggestions' => $suggestions, 'notes' => $notes];
    }

    /**
     * Analyse and store in one go.
     *
     * @param  Collection<int, Property>  $properties
     * @return array{run: PricingAssistantRun, suggestions: list<Suggestion>, notes: list<string>}
     */
    public function suggest(User $user, Collection $properties, int $horizon = PricingAlgorithm::DEFAULT_HORIZON): array
    {
        $horizon = max(1, min($horizon, PricingAlgorithm::MAX_HORIZON));

        return $this->store($user, $this->analyse($properties, $horizon), $horizon);
    }
}
