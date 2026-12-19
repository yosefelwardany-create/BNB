<?php

declare(strict_types=1);

namespace App\Domain\Operations\Bots;

use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\LanguageGuess;
use App\Domain\Operations\Board\Actor;
use App\Domain\Operations\Board\BoardColumn;
use App\Domain\Operations\Board\BotSettings;
use App\Domain\Operations\Board\CardActions;
use App\Domain\Operations\Board\CardMoveRefused;
use App\Domain\Operations\Board\CardSource;
use App\Domain\Operations\Board\Labels;
use App\Domain\Operations\Enums\TaskKind;
use App\Domain\Operations\Enums\TaskPriority;
use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskChange;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The property agents looking after the Operations board.
 *
 * Fixed rules, the same for every property, run when something happens (a
 * guest writes, a booking is made, moved or cancelled, a clean is created or
 * finished) and every fifteen minutes in case something was missed:
 *
 *  - a guest reports a problem: a card, labelled, with a deadline that fits
 *    the stay (within hours when it is urgent);
 *  - a guest asks for something to be ready: a "guest request" card due
 *    before it is needed;
 *  - a booking is made: the clean before the arrival is looked after, or,
 *    with none, a card to get the place ready;
 *  - a booking moves: the deadlines that follow it move; it is cancelled:
 *    the cards for it come off the board, restorably;
 *  - the guest says it is fixed, or the clean before an arrival is done: the
 *    card goes to Done;
 *  - a deadline passes: "overdue"; arrival and departure days are labelled.
 *
 * Only for a property whose agent is switched on, while the bots are on for
 * the organization, and never in a conversation where a person paused the
 * agent. Every change is written down with its reason and where it came from.
 * A person's decision is final: a field a person changed or a change they
 * undid is not touched again by the bots. Nothing is ever sent to anybody.
 */
final class OperationsBot
{
    public const RULE_PROBLEM = 'problem_report';

    public const RULE_REQUEST = 'guest_request';

    public const RULE_PREPARE = 'arrival_preparation';

    public const RULE_TURNOVER = 'turnover_link';

    public const RULE_COVERED = 'covered_by_turnover';

    public const RULE_CANCELLED = 'booking_cancelled';

    public const RULE_DATES = 'booking_dates_changed';

    public const RULE_REPORTED_DONE = 'reported_done';

    public const RULE_TURNOVER_DONE = 'turnover_done';

    public const RULE_OVERDUE = 'overdue';

    public const RULE_DAY = 'arrival_or_departure_day';

    public const RULE_LOOK_AFTER = 'look_after';

    /** How far ahead arrivals are prepared for. */
    public const HORIZON_DAYS = 14;

    /** How far back the sweep reads guest messages it may have missed. */
    public const MESSAGE_HOURS = 6;

    /** A card a person removed is not raised again for the same thing within this. */
    public const REMOVED_QUIET_DAYS = 7;

    /** The turnover scheduler's cards. */
    private const TURNOVER = 'turnover_scheduler';

    /** Requests the clean before an arrival takes care of. */
    private const SET_UP_BY_CLEAN = ['extra_bed', 'cot', 'high_chair'];

    public function __construct(
        private readonly CardActions $cards,
        private readonly BotSettings $settings,
        private readonly BotDeadlines $deadlines,
        private readonly AIProviderRegistry $providers,
        private readonly TenantContext $tenancy,
    ) {}

    // ==================================================================
    // A guest wrote
    // ==================================================================

    public function onGuestMessage(Message $message): void
    {
        $conversation = Conversation::query()->with(['property', 'guest', 'reservation.property', 'reservation.guest'])->find($message->conversation_id);

        if (! $this->readable($message, $conversation)) {
            return;
        }

        /** @var Property $property */
        $property = $conversation->property;

        if (! $this->settings->mayAct($property) || Cache::has($this->readKey($message))) {
            return;
        }

        $signals = GuestWords::read(...$this->wordsOf($message));

        if ($signals === []) {
            $signals = $this->readTranslated($message, $property);
        }

        $reservation = $this->reservationOf($conversation);
        $actor = Actor::agent($property);

        foreach ($signals as $signal) {
            match ($signal->type) {
                GuestSignal::DONE => $this->closeReported($message, $conversation, $signal, $actor),
                GuestSignal::PROBLEM => $this->reportProblem($message, $conversation, $reservation, $signal, $property, $actor),
                GuestSignal::REQUEST => $this->recordRequest($message, $conversation, $reservation, $signal, $property, $actor),
                default => null,
            };
        }

        Cache::put($this->readKey($message), true, now()->addDays(7));
    }

    private function readable(Message $message, ?Conversation $conversation): bool
    {
        return $conversation !== null
            && $message->direction === Message::INBOUND
            && ! $message->is_internal_note
            && ! $message->is_ai_generated
            && in_array($message->author_type, ['guest', null], true)
            && $conversation->participant_type === 'guest'
            && $conversation->property !== null
            // A person paused the agent for this guest: it stays out of it.
            && $conversation->agent_paused_at === null
            && trim((string) $message->body) !== '';
    }

    private function readKey(Message $message): string
    {
        return 'ops-bot:read:'.$message->getKey();
    }

    /**
     * The guest's words, and the inbox's translation of them when there is
     * one. The translation first: a card is easier to read in the team's
     * language.
     *
     * @return list<string>
     */
    private function wordsOf(Message $message): array
    {
        $translated = $message->metadata['translation']['text'] ?? null;

        return array_values(array_filter([
            is_string($translated) && trim($translated) !== '' ? $translated : null,
            (string) $message->body,
        ]));
    }

    /**
     * Nothing recognised and the message is not plainly English: the
     * property's AI provider is asked for a translation to read, when one is
     * set up. Read only, never sent.
     *
     * @return list<GuestSignal>
     */
    private function readTranslated(Message $message, Property $property): array
    {
        $body = (string) $message->body;

        if (LanguageGuess::isPlainly($body, 'en') || LanguageGuess::hasNoWords($body)) {
            return [];
        }

        try {
            $provider = $this->providers->forProperty($property);

            if (! $provider->isLive()) {
                return [];
            }

            $translation = $provider->translateGuestMessage(Str::limit($body, 2000, ''), 'en');

            return $translation->sameLanguage || trim($translation->text) === ''
                ? []
                : GuestWords::read($translation->text);
        } catch (Throwable) {
            return [];
        }
    }

    /** The booking a conversation is about, or the guest's current or next stay at the property. */
    private function reservationOf(Conversation $conversation): ?Reservation
    {
        if ($conversation->reservation !== null) {
            return $conversation->reservation;
        }

        if ($conversation->guest_id === null) {
            return null;
        }

        return Reservation::query()
            ->with(['property', 'guest'])
            ->where('guest_id', $conversation->guest_id)
            ->where('property_id', $conversation->property_id)
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->where('check_out_date', '>=', CarbonImmutable::now()->subDay()->toDateString())
            ->orderBy('check_in_date')
            ->first();
    }

    // ------------------------------------------------------------------
    // Problems
    // ------------------------------------------------------------------

    private function reportProblem(Message $message, Conversation $conversation, ?Reservation $reservation, GuestSignal $signal, Property $property, Actor $actor): void
    {
        $category = (string) $signal->key;
        $guest = $this->guestName($conversation, $reservation);
        $source = CardSource::message($message, $guest);

        // "It is still not working": about the card already open for this guest.
        if ($category === 'repair') {
            $open = $this->openProblemCards($conversation)->first();

            if ($open !== null) {
                $this->followUp($open, $message, $signal, $guest, $source, $actor);

                return;
            }
        }

        $base = sprintf('ops-bot:issue:%s:%s', $conversation->getKey(), $category);
        $latest = $this->latestCard($base);

        if ($latest !== null) {
            if ($latest->isRemoved()) {
                // Taken off the board by a person (or a bot) lately: leave it off.
                if ($latest->removed_at !== null && $latest->removed_at->greaterThan(now()->subDays(self::REMOVED_QUIET_DAYS))) {
                    return;
                }
            } elseif ($latest->status->isOpen()) {
                $this->followUp($latest, $message, $signal, $guest, $source, $actor);

                return;
            } elseif (in_array($message->getKey(), (array) ($this->memory($latest)['message_ids'] ?? []), true)) {
                return;
            }
        }

        $spec = GuestWords::PROBLEMS[$category] ?? GuestWords::PROBLEMS['repair'];
        $deadline = $this->deadlines->forProblem($property, $reservation, $signal->urgent);
        $priority = match (true) {
            $signal->urgent => TaskPriority::Urgent,
            $deadline['in_house'] => TaskPriority::High,
            default => TaskPriority::Normal,
        };
        $excerpt = GuestWords::excerpt($signal->sentence, 120);

        $this->createCard(
            $this->nextKey($base, $latest),
            [
                'title' => sprintf('%s: "%s"', $spec['name'], GuestWords::excerpt($signal->sentence, 70)),
                'property' => $property,
                'kind' => TaskKind::from($spec['kind']),
                'priority' => $priority,
                'due_at' => $deadline['at'],
                'labels' => $signal->urgent ? [...$spec['labels'], 'urgent'] : $spec['labels'],
                'reservation_id' => $reservation?->getKey(),
                'description' => $this->describe([
                    sprintf('%s wrote in the chat on %s:', $guest, $this->localStamp($property, $message->created_at ?? now())),
                    '"'.Str::limit(trim((string) $message->body), 600).'"',
                    $this->stayLine($property, $reservation),
                    'Deadline: '.$deadline['why'],
                ]),
                'metadata' => ['ops_bot' => [
                    'purpose' => 'issue',
                    'category' => $category,
                    'conversation_id' => $conversation->getKey(),
                    'message_ids' => [$message->getKey()],
                    'reservation_id' => $reservation?->getKey(),
                    'deadline' => ['rule' => $deadline['rule'], 'at' => CardActions::iso($deadline['at'])],
                    'source' => $source->toArray(),
                ]],
            ],
            $actor,
            sprintf('%s reported %s in the chat: "%s". %s', $guest, $this->problemWords($category), $excerpt, $deadline['why']),
            $source,
            self::RULE_PROBLEM,
        );
    }

    /** The guest wrote about it again: noted, and made more urgent if they say so. */
    private function followUp(Task $card, Message $message, GuestSignal $signal, string $guest, CardSource $source, Actor $actor): void
    {
        $memory = $this->memory($card);
        $ids = (array) ($memory['message_ids'] ?? []);

        if (in_array($message->getKey(), $ids, true) || $this->reportedAfter($card, $message)) {
            return;
        }

        $this->remember($card, ['message_ids' => [...$ids, $message->getKey()]]);

        if (! $signal->urgent) {
            return;
        }

        $reason = sprintf('%s wrote again, and it sounds urgent: "%s".', $guest, GuestWords::excerpt($signal->sentence, 120));

        if ($card->priority !== TaskPriority::Urgent && ! $this->cards->personDecided($card, 'priority')) {
            $card = $this->cards->update($card, ['priority' => TaskPriority::Urgent->value], $actor, $reason, $source, self::RULE_PROBLEM);
        }

        $soon = CarbonImmutable::now()->addHours(BotDeadlines::URGENT_HOURS)->startOfMinute();

        if (($card->due_at === null || $card->due_at->greaterThan($soon)) && ! $this->cards->personDecided($card, 'due_at')) {
            $this->cards->setDeadline($card, $soon, $actor, $reason, $source, self::RULE_PROBLEM);
            $this->remember($card, ['deadline' => ['rule' => 'urgent', 'at' => CardActions::iso($soon)]]);
        }
    }

    /**
     * @return EloquentCollection<int, Task>
     */
    private function openProblemCards(Conversation $conversation): EloquentCollection
    {
        return Task::query()
            ->open()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->where('generation_key', 'like', sprintf('ops-bot:issue:%s:%%', $conversation->getKey()))
            ->orderByDesc('created_at')
            ->get();
    }

    private function problemWords(string $category): string
    {
        return match ($category) {
            'safety' => 'a safety problem',
            'keys' => 'trouble with the keys or getting in',
            'hot_water' => 'a problem with the hot water',
            'supplies' => 'something missing',
            'repair' => 'something broken',
            'air_conditioning' => 'a problem with the air conditioning',
            default => sprintf('a %s problem', mb_strtolower(GuestWords::PROBLEMS[$category]['name'] ?? 'maintenance')),
        };
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    private function recordRequest(Message $message, Conversation $conversation, ?Reservation $reservation, GuestSignal $signal, Property $property, Actor $actor): void
    {
        // A request is for a stay: no committed booking still to come or
        // under way, nothing to prepare.
        if ($reservation === null
            || ! in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::CheckedIn], true)
            || $reservation->departureMoment()->isPast()) {
            return;
        }

        $type = (string) $signal->key;
        $key = sprintf('ops-bot:request:%s:%s', $reservation->getKey(), $type);
        $existing = $this->latestCard($key, exact: true);

        if ($existing !== null) {
            $ids = (array) ($this->memory($existing)['message_ids'] ?? []);

            if (! $existing->isRemoved() && $existing->status->isOpen() && ! in_array($message->getKey(), $ids, true)) {
                $this->remember($existing, ['message_ids' => [...$ids, $message->getKey()]]);
            }

            return;
        }

        $spec = GuestWords::REQUESTS[$type];
        $guest = $this->guestName($conversation, $reservation);
        $deadline = $this->deadlines->forRequest($property, $reservation, $type, $signal->aboutDeparture);
        $source = CardSource::message($message, $guest);
        $turnover = in_array($type, [...self::SET_UP_BY_CLEAN, 'early_check_in'], true) ? $this->turnoverBefore($reservation) : null;
        $leaving = $type === 'late_checkout' || $signal->aboutDeparture;

        $this->createCard(
            $key,
            [
                'title' => sprintf('%s for %s (%s %s)', $spec['name'], $guest, $leaving ? 'leaves' : 'arrives',
                    $this->deadlines->day($property, $leaving ? $reservation->departureMoment() : $reservation->arrivalMoment())),
                'property' => $property,
                'kind' => TaskKind::GuestRequest,
                'priority' => $deadline['at']->lessThan(CarbonImmutable::now()->addDay()) ? TaskPriority::High : TaskPriority::Normal,
                'due_at' => $deadline['at'],
                'labels' => [Labels::GUEST_REQUEST, $spec['label']],
                'reservation_id' => $reservation->getKey(),
                'description' => $this->describe([
                    sprintf('%s asked in the chat:', $guest),
                    '"'.Str::limit(trim((string) $message->body), 600).'"',
                    $this->stayLine($property, $reservation),
                    $turnover === null ? null : sprintf('The clean before this arrival is %s.', $turnover->reference),
                    'Deadline: '.$deadline['why'],
                    'Nothing has been said to the guest: reply in the inbox once it is decided.',
                ]),
                'metadata' => ['ops_bot' => array_filter([
                    'purpose' => 'request',
                    'category' => $type,
                    'conversation_id' => $conversation->getKey(),
                    'message_ids' => [$message->getKey()],
                    'reservation_id' => $reservation->getKey(),
                    'turnover_id' => $turnover?->getKey(),
                    'deadline' => ['rule' => $deadline['rule'], 'at' => CardActions::iso($deadline['at'])],
                    'source' => $source->toArray(),
                ], static fn ($value): bool => $value !== null)],
            ],
            $actor,
            sprintf('%s asked in the chat: "%s". %s', $guest, GuestWords::excerpt($signal->sentence, 120), $deadline['why']),
            $source,
            self::RULE_REQUEST,
        );
    }

    // ------------------------------------------------------------------
    // "It is fixed"
    // ------------------------------------------------------------------

    private function closeReported(Message $message, Conversation $conversation, GuestSignal $signal, Actor $actor): void
    {
        // Read again later (the sweep, a retry), "it works now" says nothing
        // about a problem the guest reported after writing it.
        $open = $this->openProblemCards($conversation)
            ->reject(fn (Task $card): bool => $this->reportedAfter($card, $message))
            ->values();

        $targets = $signal->key === null
            // "It works now" closes the one thing this guest reported, and
            // decides nothing when there is more than one.
            ? ($open->count() === 1 ? $open : new EloquentCollection)
            : $open->filter(fn (Task $card): bool => ($this->memory($card)['category'] ?? null) === $signal->key);

        $guest = $this->guestName($conversation, $conversation->reservation);
        $source = CardSource::message($message, $guest);

        foreach ($targets as $card) {
            $done = (array) ($this->memory($card)['done_message_ids'] ?? []);

            if (in_array($message->getKey(), $done, true) || $this->cards->botChangeUndone($card, TaskChange::MOVED)) {
                continue;
            }

            $this->remember($card, ['done_message_ids' => [...$done, $message->getKey()]]);

            try {
                $this->cards->move($card, BoardColumn::Done, $actor,
                    sprintf('%s said in the chat that it is sorted: "%s".', $guest, GuestWords::excerpt($signal->sentence, 120)),
                    $source, self::RULE_REPORTED_DONE);
            } catch (CardMoveRefused) {
                // Checklist items outstanding: a person finishes it.
            }
        }
    }

    // ==================================================================
    // Bookings
    // ==================================================================

    /** A booking was made or confirmed. */
    public function onReservationBooked(Reservation $reservation): void
    {
        $reservation->loadMissing(['property', 'guest']);
        $property = $reservation->property;

        if ($property === null || ! $this->settings->mayAct($property)) {
            return;
        }

        if ($reservation->status->isCancelled()) {
            $this->onReservationCancelled($reservation);

            return;
        }

        if (! $reservation->status->isCommitted()) {
            return;
        }

        $this->prepareFor($reservation, $property);
        $this->lookAfterDepartureClean($reservation, $property);
    }

    /** A booking's dates, unit or guests changed. */
    public function onReservationChanged(Reservation $reservation): void
    {
        $reservation->loadMissing(['property', 'guest']);
        $property = $reservation->property;

        if ($property === null || ! $this->settings->mayAct($property)) {
            return;
        }

        if ($reservation->status->isCancelled()) {
            $this->onReservationCancelled($reservation);

            return;
        }

        $this->moveDeadlinesFor($reservation, $property);

        if ($reservation->status->isCommitted()) {
            $this->prepareFor($reservation, $property);
        }
    }

    /** A booking was cancelled: its open cards come off the board, restorably. */
    public function onReservationCancelled(Reservation $reservation): void
    {
        $reservation->loadMissing(['property', 'guest']);
        $property = $reservation->property;

        if ($property === null || ! $this->settings->mayAct($property)) {
            return;
        }

        $actor = Actor::agent($property);
        $source = CardSource::reservation($reservation);

        $cards = Task::query()
            ->open()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->where('reservation_id', $reservation->getKey())
            ->get();

        foreach ($cards as $card) {
            $memory = $this->memory($card);

            // A problem in the flat is still a problem after the booking goes.
            if (! in_array($memory['purpose'] ?? null, ['request', 'prepare'], true) || ! empty($memory['cancellation_handled'])) {
                continue;
            }

            $this->remember($card, ['cancellation_handled' => true]);
            $this->cards->remove($card, $actor,
                sprintf('Booking %s was cancelled, so this is no longer needed. Restore it if it still is.', $reservation->confirmation_code),
                $source, self::RULE_CANCELLED);
        }
    }

    /**
     * Make sure the property will be ready for an arrival: the clean before it
     * is looked after when there is one, and a card to get the place ready
     * when there is not.
     */
    private function prepareFor(Reservation $arrival, Property $property): void
    {
        if ($arrival->status !== ReservationStatus::Confirmed) {
            return;
        }

        $at = $arrival->arrivalMoment();

        if ($at->isPast() || $at->greaterThan(CarbonImmutable::now()->addDays(self::HORIZON_DAYS))) {
            return;
        }

        $actor = Actor::agent($property);
        $preceding = $this->precedingStay($arrival);
        $turnover = $preceding === null ? null : $this->turnoverOf($preceding);
        $prepKey = 'ops-bot:prepare:'.$arrival->getKey();
        $prep = $this->latestCard($prepKey, exact: true);

        if ($turnover !== null && ! $turnover->isRemoved() && $turnover->status->isOpen()) {
            $this->linkTurnover($turnover, $arrival, $property, $actor);
            $this->retirePreparation($prep, $turnover, $actor);

            return;
        }

        // The clean before this arrival is done (or a person dealt with it):
        // nothing to prepare.
        if ($turnover !== null || $prep !== null) {
            return;
        }

        $guest = $this->guestName(null, $arrival);
        $deadline = $this->deadlines->forPreparation($property, $arrival);
        $source = CardSource::reservation($arrival);

        $this->createCard(
            $prepKey,
            [
                'title' => sprintf('Get %s ready for %s (arrives %s)', $property->displayName(), $guest, $this->deadlines->day($property, $at)),
                'property' => $property,
                'kind' => TaskKind::Preparation,
                'priority' => $at->lessThan(CarbonImmutable::now()->addDay()) ? TaskPriority::High : TaskPriority::Normal,
                'due_at' => $deadline['at'],
                'labels' => [Labels::ARRIVAL],
                'reservation_id' => $arrival->getKey(),
                'unit_id' => $arrival->unit_id,
                'description' => $this->describe([
                    $this->stayLine($property, $arrival),
                    'No clean is booked before this arrival, so the place needs checking and getting ready: beds made, towels, supplies, everything working.',
                ]),
                'metadata' => ['ops_bot' => [
                    'purpose' => 'prepare',
                    'reservation_id' => $arrival->getKey(),
                    'deadline' => ['rule' => $deadline['rule'], 'at' => CardActions::iso($deadline['at'])],
                    'source' => $source->toArray(),
                ]],
            ],
            $actor,
            sprintf('%s booked %s (%s); no clean is booked before they arrive %s.', $guest, $property->displayName(), $arrival->confirmation_code, $this->deadlines->moment($property, $at)),
            $source,
            self::RULE_PREPARE,
        );
    }

    /** The clean before an arrival is the bot's to look after. */
    private function linkTurnover(Task $turnover, Reservation $arrival, Property $property, Actor $actor): void
    {
        $memory = $this->memory($turnover);
        $prepares = (array) ($memory['prepares'] ?? []);

        if (! in_array($arrival->getKey(), $prepares, true)) {
            $this->remember($turnover, ['prepares' => [...$prepares, $arrival->getKey()]]);
        }

        if (! $this->cards->personDecided($turnover, 'responsible_agents')) {
            $this->cards->attachAgent($turnover, $property, $actor,
                sprintf('This clean gets %s ready for %s, who arrives %s (booking %s).',
                    $property->displayName(), $this->guestName(null, $arrival), $this->deadlines->moment($property, $arrival->arrivalMoment()), $arrival->confirmation_code),
                CardSource::reservation($arrival), self::RULE_TURNOVER);
        }

        // Request cards the clean takes care of are linked to it.
        Task::query()
            ->open()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->where('reservation_id', $arrival->getKey())
            ->get()
            ->each(function (Task $card) use ($turnover): void {
                $memory = $this->memory($card);

                if (($memory['purpose'] ?? null) === 'request' && ($memory['turnover_id'] ?? null) === null
                    && in_array($memory['category'] ?? null, [...self::SET_UP_BY_CLEAN, 'early_check_in'], true)) {
                    $this->remember($card, ['turnover_id' => $turnover->getKey()]);
                }
            });
    }

    /** A preparation card the clean now covers comes off the board. */
    private function retirePreparation(?Task $prep, Task $turnover, Actor $actor): void
    {
        if ($prep === null || $prep->isRemoved() || ! $prep->status->isOpen() || ! empty($this->memory($prep)['covered_handled'])) {
            return;
        }

        $this->remember($prep, ['covered_handled' => true, 'turnover_id' => $turnover->getKey()]);
        $this->cards->remove($prep, $actor,
            sprintf('The clean %s now gets the place ready for this arrival, so this card is not needed.', $turnover->reference),
            CardSource::task($turnover), self::RULE_COVERED);
    }

    /** The clean after a booking leaves is looked after by the property's agent. */
    private function lookAfterDepartureClean(Reservation $reservation, Property $property): void
    {
        $turnover = $this->turnoverOf($reservation);

        if ($turnover === null || $turnover->isRemoved() || ! $turnover->status->isOpen()
            || $this->cards->personDecided($turnover, 'responsible_agents')) {
            return;
        }

        $this->cards->attachAgent($turnover, $property, Actor::agent($property),
            sprintf('Booking %s leaves %s; this is the clean after it.', $reservation->confirmation_code, $this->deadlines->moment($property, $reservation->departureMoment())),
            CardSource::reservation($reservation), self::RULE_TURNOVER);
    }

    /** The deadlines that follow a booking's dates move with them. */
    private function moveDeadlinesFor(Reservation $reservation, Property $property): void
    {
        $actor = Actor::agent($property);

        $cards = Task::query()
            ->open()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->where('reservation_id', $reservation->getKey())
            ->get();

        foreach ($cards as $card) {
            $plan = (array) ($this->memory($card)['deadline'] ?? []);
            $rule = (string) ($plan['rule'] ?? '');

            if (! $this->deadlines->followsBooking($rule)) {
                continue;
            }

            $at = $this->deadlines->atFor($rule, $property, $reservation);

            if ($at === null || CardActions::sameInstant(CardActions::iso($card->due_at), CardActions::iso($at))) {
                continue;
            }

            // Somebody set this deadline by hand: theirs to keep.
            if ($this->cards->personDecided($card, 'due_at')) {
                continue;
            }

            $this->remember($card, ['deadline' => ['rule' => $rule, 'at' => CardActions::iso($at)]]);
            $this->cards->setDeadline($card, $at, $actor,
                sprintf('Booking %s moved: it is now %s to %s.', $reservation->confirmation_code,
                    $this->deadlines->day($property, $reservation->arrivalMoment()), $this->deadlines->day($property, $reservation->departureMoment())),
                CardSource::reservation($reservation), self::RULE_DATES);
        }
    }

    // ==================================================================
    // Cleans
    // ==================================================================

    /** A clean was scheduled: looked after, and linked to the arrival it is for. */
    public function onTaskCreated(Task $task): void
    {
        if ($task->generated_by !== self::TURNOVER || $task->reservation_id === null) {
            return;
        }

        $departing = Reservation::query()->with(['property', 'guest'])->find($task->reservation_id);
        $property = $departing?->property;

        if ($departing === null || $property === null || ! $this->settings->mayAct($property)) {
            return;
        }

        $this->lookAfterDepartureClean($departing, $property);

        $next = $this->nextStay($departing);

        if ($next !== null && $next->arrivalMoment()->isFuture()
            && $next->arrivalMoment()->lessThan(CarbonImmutable::now()->addDays(self::HORIZON_DAYS))) {
            $actor = Actor::agent($property);
            $this->linkTurnover($task, $next, $property, $actor);
            $this->retirePreparation($this->latestCard('ops-bot:prepare:'.$next->getKey(), exact: true), $task, $actor);
        }
    }

    /** A clean was finished: the cards it took care of are done. */
    public function onTaskCompleted(Task $task): void
    {
        if ($task->generated_by !== self::TURNOVER) {
            return;
        }

        $property = Property::query()->find($task->property_id);

        if ($property === null || ! $this->settings->mayAct($property)) {
            return;
        }

        $arrivals = (array) ($this->memory($task)['prepares'] ?? []);

        $cards = Task::query()
            ->open()
            ->where('generated_by', CardActions::GENERATED_BY)
            ->where(function ($query) use ($arrivals, $task): void {
                $query->where('metadata->ops_bot->turnover_id', $task->getKey());

                if ($arrivals !== []) {
                    $query->orWhereIn('reservation_id', $arrivals);
                }
            })
            ->get();

        $actor = Actor::agent($property);

        foreach ($cards as $card) {
            $memory = $this->memory($card);
            $purpose = $memory['purpose'] ?? null;

            $doneByClean = $purpose === 'prepare'
                || ($purpose === 'request' && in_array($memory['category'] ?? null, self::SET_UP_BY_CLEAN, true));

            if (! $doneByClean || ($memory['done_by_clean'] ?? null) === $task->getKey()
                || $this->cards->botChangeUndone($card, TaskChange::MOVED)) {
                continue;
            }

            $this->remember($card, ['done_by_clean' => $task->getKey()]);

            try {
                $this->cards->move($card, BoardColumn::Done, $actor,
                    sprintf('The clean before this arrival, %s, was finished.', $task->reference),
                    CardSource::task($task), self::RULE_TURNOVER_DONE);
            } catch (CardMoveRefused) {
                // A person finishes it.
            }
        }
    }

    /**
     * A card a person added, or moved to another property, is that
     * property's agent's to look after straight away, so there is a bot to ask
     * about it. False when the agent may not act, already looks after it, or a
     * person took it off the card.
     */
    public function lookAfter(Task $card): bool
    {
        $card->loadMissing('property');
        $property = $card->property;

        if ($property === null || $card->isRemoved() || ! $card->status->isOpen() || $card->is_recurring_template
            || ! $this->settings->mayAct($property) || $this->cards->personDecided($card, 'responsible_agents')) {
            return false;
        }

        return $this->cards->attachAgent($card, $property, Actor::agent($property),
            sprintf('Open work at %s, which this agent looks after.', $property->displayName()),
            null, self::RULE_LOOK_AFTER);
    }

    // ==================================================================
    // Every fifteen minutes
    // ==================================================================

    /**
     * What the events may have missed, and what only the clock can tell: a
     * deadline passing, the day of an arrival. Runs inside one organization.
     *
     * @return array<string, int>
     */
    public function sweep(): array
    {
        $counts = ['messages' => 0, 'arrivals' => 0, 'cancelled' => 0, 'cleans' => 0, 'looked_after' => 0, 'labels' => 0];
        $organization = $this->tenancy->organizationOrFail();

        if (! $this->settings->enabled($organization)) {
            return $counts;
        }

        $properties = Property::query()->get()
            ->filter(fn (Property $property): bool => $this->settings->mayAct($property, $organization))
            ->keyBy(fn (Property $property): string => (string) $property->getKey());

        if ($properties->isEmpty()) {
            return $counts;
        }

        $ids = $properties->keys()->all();

        $this->safely(function () use ($ids, &$counts): void {
            Message::query()
                ->where('direction', Message::INBOUND)
                ->where('created_at', '>=', now()->subHours(self::MESSAGE_HOURS))
                ->whereHas('conversation', fn ($query) => $query->whereIn('property_id', $ids)->where('participant_type', 'guest'))
                ->orderBy('created_at')
                ->limit(500)
                ->get()
                ->each(function (Message $message) use (&$counts): void {
                    $this->safely(fn () => $this->onGuestMessage($message));
                    $counts['messages']++;
                });
        });

        $this->safely(function () use ($ids, $properties, &$counts): void {
            Reservation::query()
                ->with(['property', 'guest'])
                ->whereIn('property_id', $ids)
                ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
                ->where('check_out_date', '>=', CarbonImmutable::now()->subDay()->toDateString())
                ->where('check_in_date', '<=', CarbonImmutable::now()->addDays(self::HORIZON_DAYS)->toDateString())
                ->get()
                ->each(function (Reservation $reservation) use ($properties, &$counts): void {
                    $property = $properties->get((string) $reservation->property_id);

                    $this->safely(function () use ($reservation, $property): void {
                        $this->moveDeadlinesFor($reservation, $property);
                        $this->prepareFor($reservation, $property);
                        $this->lookAfterDepartureClean($reservation, $property);
                    });
                    $counts['arrivals']++;
                });
        });

        $this->safely(function () use ($ids, &$counts): void {
            Task::query()
                ->open()
                ->where('generated_by', CardActions::GENERATED_BY)
                ->whereIn('property_id', $ids)
                ->whereHas('reservation', fn ($query) => $query->whereIn('status', [ReservationStatus::Cancelled->value, ReservationStatus::NoShow->value]))
                ->with('reservation.property')
                ->get()
                ->pluck('reservation')
                ->unique('id')
                ->each(function (Reservation $reservation) use (&$counts): void {
                    $this->safely(fn () => $this->onReservationCancelled($reservation));
                    $counts['cancelled']++;
                });
        });

        $this->safely(function () use ($ids, &$counts): void {
            Task::query()
                ->where('generated_by', self::TURNOVER)
                ->where('status', TaskStatus::Completed->value)
                ->where('completed_at', '>=', now()->subDays(2))
                ->whereIn('property_id', $ids)
                ->get()
                ->each(function (Task $turnover) use (&$counts): void {
                    $this->safely(fn () => $this->onTaskCompleted($turnover));
                    $counts['cleans']++;
                });
        });

        $counts['looked_after'] = $this->lookAfterOpenCards($properties);
        $counts['labels'] = $this->labelOverdue($properties) + $this->labelDays($properties);

        return $counts;
    }

    /**
     * Every open card at a property is its agent's to look after, so there is
     * always a bot to ask about it, unless a person took the bot off it.
     *
     * @param  Collection<string, Property>  $properties
     */
    private function lookAfterOpenCards(Collection $properties): int
    {
        $count = 0;

        Task::query()
            ->open()
            ->where('is_recurring_template', false)
            ->whereIn('property_id', $properties->keys()->all())
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('task_agents')
                    ->whereColumn('task_agents.task_id', 'tasks.id')
                    ->whereColumn('task_agents.property_id', 'tasks.property_id');
            })
            ->limit(500)
            ->get()
            ->each(function (Task $card) use ($properties, &$count): void {
                $property = $properties->get((string) $card->property_id);

                if ($property === null || $this->cards->personDecided($card, 'responsible_agents')) {
                    return;
                }

                $this->safely(function () use ($card, $property, &$count): void {
                    if ($this->cards->attachAgent($card, $property, Actor::agent($property),
                        sprintf('Open work at %s, which this agent looks after.', $property->displayName()),
                        null, self::RULE_LOOK_AFTER)) {
                        $count++;
                    }
                });
            });

        return $count;
    }

    /**
     * "overdue" on open cards past their deadline, and off again when the
     * deadline moves. Once per deadline: a person who takes it off keeps it off.
     *
     * @param  Collection<string, Property>  $properties
     */
    private function labelOverdue(Collection $properties): int
    {
        $count = 0;
        $now = CarbonImmutable::now();

        $cards = Task::query()
            ->open()
            ->where('is_recurring_template', false)
            ->whereIn('property_id', $properties->keys()->all())
            ->where(function ($query) use ($now): void {
                $query->where(fn ($q) => $q->whereNotNull('due_at')->where('due_at', '<', $now))
                    ->orWhereJsonContains('labels', Labels::OVERDUE);
            })
            ->limit(500)
            ->get();

        foreach ($cards as $card) {
            $property = $properties->get((string) $card->property_id);
            $labels = Labels::normalise($card->labelList());
            $late = $card->due_at !== null && $card->due_at->lessThan($now);
            $due = CardActions::iso($card->due_at);
            $memory = $this->memory($card);

            if ($property === null || $this->cards->personDecidedLabel($card, Labels::OVERDUE)) {
                continue;
            }

            $this->safely(function () use ($card, $property, $labels, $late, $due, $memory, &$count): void {
                if ($late && ! in_array(Labels::OVERDUE, $labels, true) && ($memory['overdue_for'] ?? null) !== $due) {
                    $this->remember($card, ['overdue_for' => $due]);
                    $this->cards->addLabels($card, [Labels::OVERDUE], Actor::agent($property),
                        sprintf('The deadline (%s) has passed and the card is not done.', $this->deadlines->moment($property, $card->due_at)),
                        null, self::RULE_OVERDUE);
                    $count++;
                } elseif (! $late && in_array(Labels::OVERDUE, $labels, true)) {
                    $this->cards->removeLabels($card, [Labels::OVERDUE], Actor::agent($property),
                        $card->due_at === null
                            ? 'The deadline was cleared, so it is no longer overdue.'
                            : sprintf('The deadline is now %s, so it is no longer overdue.', $this->deadlines->moment($property, $card->due_at)),
                        null, self::RULE_OVERDUE);
                    $count++;
                }
            });
        }

        return $count;
    }

    /**
     * "arrival today" and "checkout today" on the day, off the day after.
     *
     * @param  Collection<string, Property>  $properties
     */
    private function labelDays(Collection $properties): int
    {
        $count = 0;

        foreach ($properties as $property) {
            $today = $property->localNow()->toDateString();
            $actor = Actor::agent($property);
            $wanted = [];

            $leaving = Reservation::query()
                ->where('property_id', $property->getKey())
                ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value, ReservationStatus::CheckedOut->value])
                ->whereDate('check_out_date', $today)
                ->get();

            foreach ($leaving as $reservation) {
                $turnover = $this->turnoverOf($reservation);

                if ($turnover !== null && ! $turnover->isRemoved() && $turnover->status->isOpen()) {
                    $wanted[$turnover->getKey()][Labels::CHECKOUT_TODAY] = sprintf('Booking %s leaves today; this is the clean after it.', $reservation->confirmation_code);
                }
            }

            $arriving = Reservation::query()
                ->where('property_id', $property->getKey())
                ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
                ->whereDate('check_in_date', $today)
                ->get();

            foreach ($arriving as $reservation) {
                $why = sprintf('Booking %s arrives today.', $reservation->confirmation_code);

                Task::query()
                    ->open()
                    ->where(function ($query) use ($reservation): void {
                        $query->where(fn ($q) => $q->where('generated_by', CardActions::GENERATED_BY)->where('reservation_id', $reservation->getKey()))
                            ->orWhereJsonContains('metadata->ops_bot->prepares', $reservation->getKey());
                    })
                    ->get()
                    ->each(function (Task $card) use (&$wanted, $why): void {
                        $wanted[$card->getKey()][Labels::ARRIVAL_TODAY] = $why;
                    });
            }

            // On the day: add.
            foreach ($wanted as $taskId => $labels) {
                $card = Task::query()->find($taskId);

                if ($card === null) {
                    continue;
                }

                foreach ($labels as $label => $why) {
                    $days = (array) ($this->memory($card)['day_labels'] ?? []);

                    if (($days[$label] ?? null) === $today || in_array($label, $card->labelList(), true)
                        || $this->cards->personDecidedLabel($card, $label)) {
                        continue;
                    }

                    $this->safely(function () use ($card, $label, $why, $days, $today, $actor, &$count): void {
                        $this->remember($card, ['day_labels' => [...$days, $label => $today]]);
                        $this->cards->addLabels($card, [$label], $actor, $why, null, self::RULE_DAY);
                        $count++;
                    });
                }
            }

            // The day after: off again.
            Task::query()
                ->where('property_id', $property->getKey())
                ->where(fn ($query) => $query->whereJsonContains('labels', Labels::ARRIVAL_TODAY)->orWhereJsonContains('labels', Labels::CHECKOUT_TODAY))
                ->get()
                ->each(function (Task $card) use ($today, $actor, &$count): void {
                    $days = (array) ($this->memory($card)['day_labels'] ?? []);

                    foreach ([Labels::ARRIVAL_TODAY, Labels::CHECKOUT_TODAY] as $label) {
                        if (! in_array($label, $card->labelList(), true) || ($days[$label] ?? null) === $today
                            || $this->cards->personDecidedLabel($card, $label)) {
                            continue;
                        }

                        $this->safely(function () use ($card, $label, $actor, &$count): void {
                            $this->cards->removeLabels($card, [$label], $actor, 'That day has passed.', null, self::RULE_DAY);
                            $count++;
                        });
                    }
                });
        }

        return $count;
    }

    // ==================================================================
    // Helpers
    // ==================================================================

    /**
     * A bot card, written once: the key makes a second write for the same
     * thing (two workers, a sweep and an event) find the first instead.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createCard(string $key, array $attributes, Actor $actor, string $reason, ?CardSource $source, string $rule): ?Task
    {
        try {
            return DB::transaction(fn (): Task => $this->cards->create(
                $attributes + ['generation_key' => $key],
                $actor,
                $reason,
                $source,
                $rule,
            ));
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23505', '23000'], true)) {
                return null;
            }

            throw $exception;
        }
    }

    /** The newest bot card for a key, or for any numbered key under it. */
    private function latestCard(string $key, bool $exact = false): ?Task
    {
        return Task::includingRemoved()
            ->withTrashed()
            ->when(
                $exact,
                fn ($query) => $query->where('generation_key', $key),
                fn ($query) => $query->where('generation_key', 'like', $key.':%'),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    private function nextKey(string $base, ?Task $latest): string
    {
        $n = $latest === null ? 0 : (int) Str::afterLast((string) $latest->generation_key, ':');

        return sprintf('%s:%d', $base, $n + 1);
    }

    /** The stay that ends before an arrival, at the same place. */
    private function precedingStay(Reservation $arrival): ?Reservation
    {
        return Reservation::query()
            ->with(['property', 'guest'])
            ->where('property_id', $arrival->property_id)
            ->when($arrival->unit_id !== null, fn ($query) => $query->where('unit_id', $arrival->unit_id))
            ->blocking()
            ->whereKeyNot($arrival->getKey())
            ->where('check_out_date', '<=', $arrival->check_in_date->toDateString())
            ->orderByDesc('check_out_date')
            ->first();
    }

    /** The stay that starts after a departure, at the same place. */
    private function nextStay(Reservation $departing): ?Reservation
    {
        return Reservation::query()
            ->with(['property', 'guest'])
            ->where('property_id', $departing->property_id)
            ->when($departing->unit_id !== null, fn ($query) => $query->where('unit_id', $departing->unit_id))
            ->where('status', ReservationStatus::Confirmed->value)
            ->whereKeyNot($departing->getKey())
            ->where('check_in_date', '>=', $departing->check_out_date->toDateString())
            ->orderBy('check_in_date')
            ->first();
    }

    /** A booking's departure clean, as the turnover scheduler keys it. */
    private function turnoverOf(Reservation $reservation): ?Task
    {
        return Task::includingRemoved()
            ->where('generation_key', 'turnover:'.$reservation->getKey())
            ->first();
    }

    /** The open clean before an arrival, if there is one. */
    private function turnoverBefore(Reservation $arrival): ?Task
    {
        $preceding = $this->precedingStay($arrival);
        $turnover = $preceding === null ? null : $this->turnoverOf($preceding);

        return $turnover !== null && ! $turnover->isRemoved() && $turnover->status->isOpen() ? $turnover : null;
    }

    private function guestName(?Conversation $conversation, ?Reservation $reservation): string
    {
        $name = $conversation?->guest?->fullName() ?: $reservation?->guest?->fullName();

        return is_string($name) && trim($name) !== '' ? trim($name) : 'The guest';
    }

    private function stayLine(Property $property, ?Reservation $reservation): ?string
    {
        if ($reservation === null) {
            return null;
        }

        return sprintf('Booking %s: %s to %s at %s.', $reservation->confirmation_code,
            $this->deadlines->day($property, $reservation->arrivalMoment()),
            $this->deadlines->day($property, $reservation->departureMoment()),
            $property->displayName());
    }

    /**
     * @param  list<string|null>  $lines
     */
    private function describe(array $lines): string
    {
        return implode("\n\n", array_values(array_filter($lines, static fn (?string $line): bool => $line !== null && trim($line) !== '')));
    }

    /**
     * The bots' notes on a card (`metadata.ops_bot`): what it is for, which
     * messages fed it, what has been done about it already.
     *
     * @return array<string, mixed>
     */
    private function memory(Task $task): array
    {
        $metadata = is_array($task->metadata) ? $task->metadata : [];

        return is_array($metadata['ops_bot'] ?? null) ? $metadata['ops_bot'] : [];
    }

    /**
     * Whether the message that first reported a card's problem was written
     * after this one. A second is allowed for the clock's rounding.
     */
    private function reportedAfter(Task $card, Message $message): bool
    {
        $first = ((array) ($this->memory($card)['message_ids'] ?? []))[0] ?? null;

        if (! is_string($first) || $first === $message->getKey() || $message->created_at === null) {
            return false;
        }

        $reportedAt = Message::query()->whereKey($first)->value('created_at');

        return $reportedAt !== null
            && CarbonImmutable::parse($reportedAt)->greaterThan(CarbonImmutable::parse($message->created_at)->addSecond());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function remember(Task $task, array $values): void
    {
        $metadata = is_array($task->metadata) ? $task->metadata : [];
        $metadata['ops_bot'] = array_replace($this->memory($task), $values);
        $task->metadata = $metadata;
        $task->save();
    }

    /** One card going wrong never stops the rest of a sweep. */
    private function safely(\Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** "Fri 19 Dec, 09:12" in the property's clock. */
    private function localStamp(Property $property, \DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone($property->timezone ?: 'UTC')->format('D j M, H:i');
    }
}
