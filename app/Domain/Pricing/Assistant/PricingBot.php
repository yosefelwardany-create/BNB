<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Assistant;

use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Pricing\Assistant\Data\PropertyAnalysis;
use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Models\PricingAssistantMessage;
use App\Domain\Pricing\Models\PricingAssistantRun;
use App\Domain\Pricing\Models\PricingAssistantThread;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The pricing bot's chat: one thread per person per scope (one property, or
 * all of theirs), answered from the same reading and algorithm as the
 * suggestions list.
 *
 * With a live language model connected, the wording is the model's, given
 * the method and only the computed figures, and told never to invent market
 * data. Without one (the local or null provider), or when it fails, the
 * answer is written from the figures directly by {@see ReplyWriter}. When
 * asked what to do or what is needed, the reply carries a stored run of
 * suggestions the person can tick and accept.
 */
final class PricingBot
{
    public const NAME = 'Pricing bot';

    /** Messages a thread shows, newest last. */
    public const HISTORY = 50;

    /** Earlier messages given to a model as the conversation so far. */
    private const CONTEXT_TURNS = 10;

    public function __construct(
        private readonly PricingAssistant $assistant,
        private readonly AIProviderRegistry $providers,
        private readonly ReplyWriter $writer,
    ) {}

    public function thread(User $user, ?Property $property): PricingAssistantThread
    {
        return PricingAssistantThread::query()->firstOrCreate([
            'user_id' => $user->getKey(),
            'scope_key' => $property?->getKey() ?? PricingAssistantThread::ALL,
        ], [
            'property_id' => $property?->getKey(),
        ]);
    }

    /**
     * @return Collection<int, PricingAssistantMessage>
     */
    public function messages(PricingAssistantThread $thread): Collection
    {
        return $thread->messages()
            ->with('run')
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * Answer a question: the person's message and the bot's reply, stored.
     *
     * @return array{0: PricingAssistantMessage, 1: PricingAssistantMessage}
     */
    public function ask(User $user, ?Property $property, string $question): array
    {
        $thread = $this->thread($user, $property);
        $earlier = $this->messages($thread)->take(-self::CONTEXT_TURNS)->values();

        $asked = $thread->messages()->create([
            'role' => PricingAssistantMessage::ROLE_USER,
            'content' => trim($question),
        ]);

        $properties = $property !== null ? collect([$property]) : $this->named($question, $this->assistant->properties($user));
        $today = $this->today($properties);
        $dates = DatePhrases::find($question, $today);
        $horizon = PricingAlgorithm::DEFAULT_HORIZON;

        if ($dates !== null) {
            $horizon = (int) min(PricingAlgorithm::MAX_HORIZON, max($horizon, $today->diffInDays(CarbonImmutable::parse($dates['to'])) + 1));
        }

        $analyses = $this->assistant->analyse($properties, $horizon);
        $run = null;
        $suggestions = null;

        if (ReplyWriter::wantsSuggestions($question) && $analyses !== []) {
            // A reply with nothing to tick carries no run: it says why instead.
            $suggestions = [];

            // Asked about some nights ("this month"), only what touches
            // them is suggested.
            $touches = fn (Suggestion $suggestion): bool => $dates === null || $suggestion->overlaps($dates);

            if (array_filter($analyses, fn (PropertyAnalysis $analysis): bool => array_filter($analysis->suggestions, $touches) !== []) !== []) {
                $stored = $this->assistant->store($user, $analyses, $horizon, PricingAssistantRun::SOURCE_CHAT, $dates);
                $run = $stored['run'];
                $suggestions = $stored['suggestions'];
            }
        }

        [$text, $provider, $model] = $this->compose($question, $earlier, $analyses, $suggestions, $dates, $property === null);

        $reply = $thread->messages()->create([
            'role' => PricingAssistantMessage::ROLE_ASSISTANT,
            'content' => $text,
            'run_id' => $run?->getKey(),
            'suggestion_ids' => $run === null ? null : array_map(fn (Suggestion $suggestion): string => $suggestion->id, $suggestions ?? []),
            'provider' => $provider,
            'model' => $model,
        ]);

        $thread->touch();

        return [$asked, $reply->load('run')];
    }

    public function clear(PricingAssistantThread $thread): void
    {
        $thread->messages()->delete();
    }

    /**
     * @param  Collection<int, PricingAssistantMessage>  $earlier
     * @param  list<PropertyAnalysis>  $analyses
     * @param  list<Suggestion>|null  $suggestions
     * @param  array{from: string, to: string}|null  $dates
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function compose(string $question, Collection $earlier, array $analyses, ?array $suggestions, ?array $dates, bool $allProperties): array
    {
        $local = fn (): array => [$this->writer->write($question, $analyses, $suggestions, $dates), 'local', null];
        $provider = $this->liveProvider();

        if ($provider === null || $analyses === []) {
            return $local();
        }

        try {
            $completion = $provider->draftReply(
                new AIMessageContext(
                    messages: array_merge(
                        $earlier->map(fn (PricingAssistantMessage $message): array => [
                            'role' => $message->role === PricingAssistantMessage::ROLE_USER ? 'guest' : 'host',
                            'body' => $message->content,
                        ])->all(),
                        [['role' => 'guest', 'body' => $question]],
                    ),
                    reservation: ['subject' => 'pricing', 'scope' => $allProperties ? 'all properties' : $analyses[0]->history->propertyName],
                    property: $this->facts($analyses, $suggestions, $dates),
                    guestLanguage: 'English',
                ),
                $this->instruction($suggestions),
            );
        } catch (Throwable $e) {
            Log::warning('The pricing bot could not reach its language model; it answered from the figures.', ['error' => $e::class]);

            return $local();
        }

        $text = $this->clean($completion->text);

        if ($text === '') {
            return $local();
        }

        return [$text, $completion->provider, $completion->model];
    }

    private function liveProvider(): ?AIProviderInterface
    {
        try {
            $provider = $this->providers->default();
        } catch (Throwable) {
            return null;
        }

        return $provider->isLive() && $provider->key() !== 'bot' ? $provider : null;
    }

    /**
     * @param  list<Suggestion>|null  $suggestions  Attached to the reply; [] when asked for but there are none; null when not asked for.
     */
    private function instruction(?array $suggestions): string
    {
        return implode("\n", [
            'You are the '.self::NAME.' inside Habitat, a property management system. You help the team price their own holiday rentals to earn the most from revenue and occupancy together.',
            'Answer the latest question from the team member, not a guest, using only the figures in PROPERTY. Habitat computed them from each property\'s own bookings, calendar and prices.',
            'Habitat has no market, competitor, event or search data. Never invent such data or any figure that is not given; when something is missing, say so plainly.',
            'The method, the same for every property: occupancy by day of the week and month from the past year, shrunk toward the overall rate when samples are small; booking pace (booked now against what is usually booked by this point); suggestions of 5% to 20% steps, never below the minimum nightly price and never on prices a person set by hand; gap nights shorter than the minimum stay get a lower minimum stay; effects use an assumed elasticity of -1.5, which is an assumption and not measured.',
            match (true) {
                $suggestions === null => 'If the person wants suggestions they can accept, tell them to ask what to do.',
                $suggestions === [] => 'There are no suggestions to accept right now. Say so, and why, from the figures and notes in PROPERTY.',
                default => 'The suggestions in PROPERTY are shown under your message with checkboxes and an Accept button, and every accepted batch can be undone. Name the most important ones by their titles, say briefly why, and tell the person to tick the ones they want and press Accept.',
            },
            'You cannot change anything yourself and never claim you did.',
            'Write plain text: short lines, "- " for bullet points, no headings, tables, bold or emoji, plain ASCII punctuation. Keep it under 180 words. Sign nothing.',
        ]);
    }

    /**
     * What the model is given: the figures, nothing else.
     *
     * @param  list<PropertyAnalysis>  $analyses
     * @param  list<Suggestion>|null  $suggestions
     * @param  array{from: string, to: string}|null  $dates
     * @return array<string, mixed>
     */
    private function facts(array $analyses, ?array $suggestions, ?array $dates): array
    {
        $properties = [];

        foreach (array_slice($analyses, 0, 20) as $analysis) {
            $row = [
                'name' => $analysis->history->propertyName,
                'currency' => $analysis->history->currency,
                'today' => $analysis->history->today->toDateString(),
                'metrics' => $analysis->insight->metrics,
                'data_notes' => $analysis->insight->dataNotes,
                'pace' => array_map(fn (array $row): array => array_intersect_key($row, array_flip(['from', 'to', 'booked', 'usual', 'status'])), array_values($analysis->pace)),
                'gaps_too_short_to_book' => array_values(array_map(
                    fn (array $gap): array => ['from' => $gap['from'], 'to' => $gap['to'], 'nights' => $gap['nights'], 'min_stay' => $gap['min_stay']],
                    array_filter($analysis->gaps, fn (array $gap): bool => $gap['orphan']),
                )),
                'facts' => $analysis->facts,
                'notes' => $analysis->notes,
            ];

            if ($dates !== null) {
                $row['nights_asked_about'] = [];

                foreach ($analysis->nights as $date => $night) {
                    if ($date >= $dates['from'] && $date <= $dates['to']) {
                        $row['nights_asked_about'][$date] = [
                            'price' => Wording::major((int) $night['price'], $analysis->history->currency),
                            'state' => $night['booked'] ? 'booked' : ($night['open'] ? 'open' : 'closed'),
                            'min_stay' => $night['min_stay'],
                            'manual_price' => $night['manual'],
                        ];
                    }
                }
            }

            $properties[] = $row;
        }

        return [
            'properties' => $properties,
            'suggestions' => array_map(fn (Suggestion $suggestion): array => [
                'property' => $suggestion->propertyName,
                'title' => $suggestion->title,
                'reason' => $suggestion->reason,
                'effect' => $suggestion->effect?->toArray(),
                'data_missing' => $suggestion->dataMissing,
            ], array_slice($suggestions ?? $this->topSuggestions($analyses), 0, 12)),
            'suggestions_are_attached' => $suggestions !== null && $suggestions !== [],
        ];
    }

    /**
     * @param  list<PropertyAnalysis>  $analyses
     * @return list<Suggestion>
     */
    private function topSuggestions(array $analyses): array
    {
        $all = [];

        foreach ($analyses as $analysis) {
            array_push($all, ...array_slice($analysis->suggestions, 0, 3));
        }

        return $all;
    }

    /** A model's text as plain, ASCII, markdown-free lines. */
    private function clean(string $text): string
    {
        $text = Wording::ascii($text);
        $text = (string) preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
        $text = (string) preg_replace('/^#+\s*/m', '', $text);
        $text = (string) preg_replace('/^\s*[*]\s+/m', '- ', $text);

        return trim(Str::limit($text, 4000, ''));
    }

    /**
     * In the all-properties chat, a question naming a property is about
     * that one.
     *
     * @param  Collection<int, Property>  $properties
     * @return Collection<int, Property>
     */
    private function named(string $question, Collection $properties): Collection
    {
        $text = Str::lower(Str::ascii($question));

        $named = $properties->filter(function (Property $property) use ($text): bool {
            $words = array_filter(
                preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($property->displayName()))) ?: [],
                fn (string $word): bool => strlen($word) >= 4 && ! in_array($word, ['apartment', 'house', 'flat', 'studio', 'room', 'suite', 'villa', 'loft', 'home', 'the'], true),
            );

            foreach ($words as $word) {
                if (preg_match('/\b'.preg_quote($word, '/').'\b/', $text) === 1) {
                    return true;
                }
            }

            return false;
        })->values();

        return $named->isEmpty() ? $properties : $named;
    }

    /**
     * @param  Collection<int, Property>  $properties
     */
    private function today(Collection $properties): CarbonImmutable
    {
        $zone = $properties->first()?->timezone ?: 'UTC';

        try {
            return CarbonImmutable::parse(CarbonImmutable::now($zone)->toDateString());
        } catch (Throwable) {
            return CarbonImmutable::today();
        }
    }
}
