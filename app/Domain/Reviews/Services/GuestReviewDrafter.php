<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Integrations\Contracts\AIProviderInterface;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reviews\Exceptions\GuestReviewRefused;
use App\Domain\Reviews\Models\GuestReview;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The property's agent drafts the host's review of a guest, for a person to
 * read, change and post.
 *
 * What the agent reads: the chat with the guest and the team's notes on it,
 * the stay's dates and party size, and the property's name. Never the guest's
 * contact details or booking codes: they are taken out of everything it reads
 * and out of what it writes, and the guest is named by first name only.
 *
 * Through the property's own provider (the same one that answers its guests),
 * or the account's live AI where the property's is its own chat bot or is not
 * live. With neither, nothing is drafted, and the person is told so.
 */
final class GuestReviewDrafter
{
    /** The most recent messages the agent reads. */
    private const MESSAGES = 40;

    private const LABELS = [
        'CLEANLINESS' => 'cleanliness',
        'COMMUNICATION' => 'communication',
        'HOUSE RULES' => 'respect_house_rules',
        'RESPECT HOUSE RULES' => 'respect_house_rules',
        'RECOMMEND' => 'recommend',
        'PUBLIC' => 'public_review',
        'PUBLIC REVIEW' => 'public_review',
        'PRIVATE' => 'private_note',
        'PRIVATE NOTE' => 'private_note',
    ];

    public function __construct(private readonly AIProviderRegistry $providers) {}

    /**
     * @return array{scores: array<string, int|null>, public_review: ?string, private_note: ?string, recommend: ?bool}
     *
     * @throws GuestReviewRefused when no AI can write it
     */
    public function draft(Conversation $conversation, Reservation $reservation): array
    {
        $property = $reservation->property;
        $provider = $property === null ? null : $this->providerFor($property);

        if ($provider === null) {
            throw new GuestReviewRefused('No AI is connected that can write this review, so the agent cannot draft it. Write it below instead.');
        }

        [, $references] = LearningRedactor::identifiersOf($conversation);
        $redactor = new LearningRedactor([], $references);
        $brief = AgentBrief::fromSettings($property->settings);
        $guest = $conversation->guest;
        $firstName = $guest?->first_name ?: Str::before((string) ($guest?->display_name ?? ''), ' ');

        $context = new AIMessageContext(
            messages: $this->transcript($conversation, $redactor),
            reservation: array_filter([
                'check_in' => $reservation->check_in_date?->toDateString(),
                'check_out' => $reservation->check_out_date?->toDateString(),
                'nights' => $reservation->nights === null ? null : (int) $reservation->nights,
                'guests' => $reservation->guestCounts()['total'] ?? null,
                'booked_on' => 'Airbnb',
                'status' => 'checked out',
            ], static fn (mixed $value): bool => $value !== null),
            property: array_filter(['name' => $property->displayName()]),
            guestName: $firstName === '' ? null : $firstName,
            guestLanguage: 'en',
            organizationVoice: $brief->persona,
        );

        try {
            $completion = $provider->draftReply($context, $this->instruction());
        } catch (Throwable $e) {
            // The reason only: never the guest's words.
            Log::warning('Drafting a review of a guest failed.', [
                'conversation_id' => $conversation->getKey(),
                'error' => $e::class,
            ]);

            throw new GuestReviewRefused('The agent could not draft this review just now. Try again, or write it below.');
        }

        return $this->parse($completion->text, $redactor);
    }

    private function providerFor(Property $property): ?AIProviderInterface
    {
        try {
            $provider = $this->providers->forProperty($property);
        } catch (Throwable) {
            $provider = null;
        }

        if ($provider !== null && $provider->isLive() && $provider->key() !== 'bot') {
            return $provider;
        }

        return ReviewAutoReplies::liveProvider($this->providers);
    }

    /**
     * The chat, oldest first: the guest's words, the team's replies, and the
     * team's notes marked as notes. Each one scrubbed of contact details.
     *
     * @return list<array{role: string, body: string, sent_at?: string}>
     */
    private function transcript(Conversation $conversation, LearningRedactor $redactor): array
    {
        $messages = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where(fn ($query) => $query->whereNull('failed_at'))
            ->orderByDesc('created_at')
            ->limit(self::MESSAGES)
            ->get(['id', 'direction', 'body', 'is_internal_note', 'sent_at', 'created_at'])
            ->reverse();

        $turns = [];

        foreach ($messages as $message) {
            $body = trim((string) $message->body);

            if ($body === '') {
                continue;
            }

            $body = $redactor->scrub(Str::limit($body, 1500));
            $note = $message->direction === Message::INTERNAL || $message->is_internal_note;

            $turns[] = array_filter([
                'role' => $message->direction === Message::INBOUND ? 'guest' : 'host',
                'body' => $note ? '[Staff note, not seen by the guest] '.$body : $body,
                'sent_at' => ($message->sent_at ?? $message->created_at)?->toIso8601String(),
            ]);
        }

        return array_values($turns);
    }

    private function instruction(): string
    {
        return implode("\n", [
            'The stay is over. Write the host\'s review of this guest for Airbnb, for a member of staff to check before it is posted.',
            'Base it only on the conversation, the staff notes and the stay facts given. Do not invent anything that is not there.',
            'Never include a phone number, an email address, a door or lock code, a booking code or a link.',
            'Use the guest\'s first name at most once. Keep the public review to two to four warm, specific sentences for other hosts to read.',
            'Answer in exactly this form, one item per line, and nothing else:',
            'CLEANLINESS: a whole number from 1 to 5',
            'COMMUNICATION: a whole number from 1 to 5',
            'HOUSE RULES: a whole number from 1 to 5',
            'RECOMMEND: yes or no',
            'PUBLIC: the public review',
            'PRIVATE: a short private note to the guest, or leave it empty',
        ]);
    }

    /**
     * The agent's answer, as fields. Labelled lines, or the same as JSON; an
     * answer in neither form is taken as the public review alone.
     *
     * @return array{scores: array<string, int|null>, public_review: ?string, private_note: ?string, recommend: ?bool}
     */
    private function parse(string $text, LearningRedactor $redactor): array
    {
        $fields = $this->fromJson($text) ?? $this->fromLines($text);

        if ($fields === []) {
            $fields = ['public_review' => trim($text)];
        }

        $scores = [];

        foreach (GuestReview::SCORE_CATEGORIES as $category) {
            $value = $fields[$category] ?? null;
            $number = is_numeric($value) ? (int) round((float) $value)
                : (preg_match('/\b([1-5])\b/', (string) $value, $match) === 1 ? (int) $match[1] : null);
            $scores[$category] = $number !== null && $number >= 1 && $number <= 5 ? $number : null;
        }

        $recommend = $fields['recommend'] ?? null;
        $recommend = match (true) {
            is_bool($recommend) => $recommend,
            is_string($recommend) && preg_match('/^\s*(yes|true|y)\b/i', $recommend) === 1 => true,
            is_string($recommend) && preg_match('/^\s*(no|false|n)\b/i', $recommend) === 1 => false,
            default => null,
        };

        $clean = static function (mixed $value) use ($redactor): ?string {
            if (! is_string($value)) {
                return null;
            }

            $value = trim($redactor->scrub(trim($value)), " \t\n\r\"");

            return $value === '' || preg_match('/^(none|n\/a|-|empty)\.?$/i', $value) === 1 ? null : Str::limit($value, 1000, '');
        };

        return [
            'scores' => $scores,
            'public_review' => $clean($fields['public_review'] ?? null),
            'private_note' => $clean($fields['private_note'] ?? null),
            'recommend' => $recommend,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromJson(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        if (! is_array($decoded)) {
            return null;
        }

        $scores = is_array($decoded['scores'] ?? null) ? $decoded['scores'] : [];

        return array_filter([
            'cleanliness' => $scores['cleanliness'] ?? $decoded['cleanliness'] ?? null,
            'communication' => $scores['communication'] ?? $decoded['communication'] ?? null,
            'respect_house_rules' => $scores['respect_house_rules'] ?? $decoded['respect_house_rules'] ?? $scores['house_rules'] ?? $decoded['house_rules'] ?? null,
            'recommend' => $decoded['recommend'] ?? $decoded['is_reviewee_recommended'] ?? null,
            'public_review' => $decoded['public_review'] ?? $decoded['public'] ?? null,
            'private_note' => $decoded['private_note'] ?? $decoded['private_review'] ?? $decoded['private'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, string>
     */
    private function fromLines(string $text): array
    {
        $labels = implode('|', array_map(static fn (string $label): string => preg_quote($label, '/'), array_keys(self::LABELS)));
        $parts = preg_split('/^[ \t*_#-]*('.$labels.')[ \t*_]*:/mi', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (! is_array($parts) || count($parts) < 3) {
            return [];
        }

        $fields = [];

        for ($i = 1; $i < count($parts) - 1; $i += 2) {
            $key = self::LABELS[mb_strtoupper(trim($parts[$i]))] ?? null;

            if ($key !== null && ! isset($fields[$key])) {
                $fields[$key] = trim($parts[$i + 1]);
            }
        }

        return $fields;
    }
}
