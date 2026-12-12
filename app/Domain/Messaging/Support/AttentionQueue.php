<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The inbox's "Needs attention" queue: threads still in the working inbox
 * that a person should look at now, each with the reasons why, most urgent
 * first.
 *
 * A thread is in the queue for any of these, and only for activity from
 * go-live on (older threads are history):
 *
 *  - `needs_help`: the agent handed it to a person, not yet handled.
 *  - `complaint`, `money_claim`, `review_risk`: filed under that topic by the
 *    classifier (which is also where the classifier's negative sentiment and
 *    high urgency end up), with the guest's latest message unanswered.
 *  - `pending_change`: a change request from the guest on the thread's
 *    booking waiting for an answer (pending, not history).
 *  - `arrival`: the guest arrives today on the property's clock, the booking
 *    is confirmed, and no arrival details have gone out (see
 *    {@see arrivalDetailsSentSql()} for what counts as sent).
 *  - `waiting`: the guest's latest message has been unanswered for more than
 *    {@see WAIT_MINUTES} minutes.
 *
 * Every rule is a piece of SQL, so the summary counts the queue in its one
 * statement and the list reads each row's reasons in the same query that
 * reads the rows: nothing is looked up per row.
 *
 * Separate from {@see Conversation::scopeNeedsAttention()}, the dashboard's
 * narrower "needs immediate staff intervention", which is left as it was.
 */
final class AttentionQueue
{
    /** The inbox filter, and the summary's count of it. */
    public const FILTER = 'needs_attention';

    public const NEEDS_HELP = 'needs_help';

    public const COMPLAINT = ThreadTopics::COMPLAINT;

    public const MONEY_CLAIM = ThreadTopics::MONEY_CLAIM;

    public const REVIEW_RISK = ThreadTopics::REVIEW_RISK;

    public const PENDING_CHANGE = 'pending_change';

    public const ARRIVAL = 'arrival';

    public const WAITING = 'waiting';

    /** How long a guest's message may wait before the thread joins the queue. */
    public const WAIT_MINUTES = 15;

    /** Topics that are negative or urgent enough to put a thread in the queue. */
    public const URGENT_TOPICS = [self::COMPLAINT, self::MONEY_CLAIM, self::REVIEW_RISK];

    /** Reasons, most urgent first, with the label a pill shows. */
    public const LABELS = [
        self::NEEDS_HELP => 'Needs help',
        self::COMPLAINT => 'Complaint',
        self::MONEY_CLAIM => 'Money claim',
        self::REVIEW_RISK => 'Review risk',
        self::PENDING_CHANGE => 'Change request',
        self::ARRIVAL => 'Arrives today · no code sent',
        self::WAITING => 'Waiting',
    ];

    /**
     * The template placeholders that carry a way in: a message from a
     * template with either of them is an arrival message. Matched as part of
     * the name, so `{{ property.door_code }}` and the short unit variable
     * `{{ door_code }}` both count.
     */
    public const ARRIVAL_PLACEHOLDERS = ['door_code', 'check_in_instructions'];

    private readonly CarbonImmutable $since;

    private readonly CarbonImmutable $now;

    public function __construct(DateTimeInterface $since, ?DateTimeInterface $now = null)
    {
        $this->since = CarbonImmutable::instance($since)->utc();
        $this->now = CarbonImmutable::instance($now ?? now())->utc();
    }

    /**
     * Each reason as SQL on `conversations`, with its bindings.
     *
     * @return array<string, array{0: string, 1: list<mixed>}>
     */
    public function predicates(): array
    {
        $awaiting = self::awaitingSql();
        $since = $this->since->toIso8601String();
        $predicates = [
            self::NEEDS_HELP => [
                'conversations.needs_human_at IS NOT NULL AND conversations.needs_human_at >= ?',
                [$since],
            ],
        ];

        foreach (self::URGENT_TOPICS as $topic) {
            $predicates[$topic] = [
                "conversations.topics @> ?::jsonb AND {$awaiting} AND conversations.last_inbound_at >= ?",
                [json_encode([$topic]), $since],
            ];
        }

        $predicates[self::PENDING_CHANGE] = [
            'conversations.reservation_id IS NOT NULL AND EXISTS (SELECT 1 FROM reservation_alteration_requests attention_ara'
                .' WHERE attention_ara.reservation_id = conversations.reservation_id'
                .' AND attention_ara.status = ? AND attention_ara.is_history = false)',
            [ReservationAlterationRequest::PENDING],
        ];

        [$sent, $sentBindings] = self::arrivalDetailsSentSql('conversations.reservation_id');
        $today = $this->now->startOfDay();

        // Today on each property's own clock. The UTC day either side bounds
        // it first, so the zone is only worked out for bookings that could
        // be arriving today somewhere.
        $predicates[self::ARRIVAL] = [
            'conversations.reservation_id IS NOT NULL'
                .' AND COALESCE(conversations.last_message_at, conversations.created_at) >= ?'
                .' AND EXISTS (SELECT 1 FROM reservations attention_r JOIN properties attention_p ON attention_p.id = attention_r.property_id'
                .' WHERE attention_r.id = conversations.reservation_id AND attention_r.status = ?'
                .' AND attention_r.check_in_date BETWEEN ? AND ?'
                ." AND attention_r.check_in_date = (CAST(? AS timestamptz) AT TIME ZONE COALESCE(NULLIF(attention_p.timezone, ''), 'UTC'))::date)"
                ." AND NOT ({$sent})",
            [
                $since,
                ReservationStatus::Confirmed->value,
                $today->subDay()->toDateString(),
                $today->addDay()->toDateString(),
                $this->now->toIso8601String(),
                ...$sentBindings,
            ],
        ];

        $predicates[self::WAITING] = [
            "{$awaiting} AND conversations.last_inbound_at >= ? AND conversations.last_inbound_at < ?",
            [$since, $this->now->subMinutes(self::WAIT_MINUTES)->toIso8601String()],
        ];

        return $predicates;
    }

    /**
     * Narrow a query to the queue: threads in the working inbox with at
     * least one reason.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function filter(Builder $query): Builder
    {
        $predicates = $this->predicates();
        $sql = implode(' OR ', array_map(fn (array $predicate): string => '('.$predicate[0].')', $predicates));
        $bindings = array_merge(...array_map(fn (array $predicate): array => $predicate[1], array_values($predicates)));

        return $query->inbox()->whereRaw('('.$sql.')', $bindings);
    }

    /**
     * Read each row's reasons with the rows, and put the most urgent first:
     * a hand-over or an unhappy guest, then a change request, then a guest
     * arriving today with no way in, then whoever has waited longest.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function withReasons(Builder $query): Builder
    {
        $predicates = $this->predicates();

        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable().'.*');
        }

        foreach ($predicates as $reason => [$sql, $bindings]) {
            $query->selectRaw('('.$sql.') AS '.self::column($reason), $bindings);
        }

        $urgent = array_map(fn (string $reason): array => $predicates[$reason], [self::NEEDS_HELP, ...self::URGENT_TOPICS]);
        $priority = 'CASE WHEN '.implode(' OR ', array_map(fn (array $predicate): string => '('.$predicate[0].')', $urgent)).' THEN 3'
            .' WHEN ('.$predicates[self::PENDING_CHANGE][0].') THEN 2'
            .' WHEN ('.$predicates[self::ARRIVAL][0].') THEN 1 ELSE 0 END';

        $query->selectRaw($priority.' AS attention_priority', [
            ...array_merge(...array_map(fn (array $predicate): array => $predicate[1], $urgent)),
            ...$predicates[self::PENDING_CHANGE][1],
            ...$predicates[self::ARRIVAL][1],
        ]);

        // Most urgent first, then whoever has waited longest (a hand-over
        // that is not a waiting guest by its hand-over time), then the
        // newest. The id settles ties so pages never repeat or skip a row.
        return $query
            ->orderByDesc('attention_priority')
            ->orderByRaw('COALESCE(CASE WHEN '.self::awaitingSql().' THEN conversations.last_inbound_at END, conversations.needs_human_at) ASC NULLS LAST')
            ->orderByRaw('conversations.last_message_at DESC NULLS LAST')
            ->orderByDesc('conversations.id');
    }

    /**
     * A row's reasons, from the columns {@see withReasons()} read, most
     * urgent first: [{key, label, since?, minutes?}]. Null when the row was
     * read without them.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function reasonsOf(Conversation $conversation): ?array
    {
        $attributes = $conversation->getAttributes();

        if (! array_key_exists('attention_priority', $attributes)) {
            return null;
        }

        $reasons = [];

        foreach (array_keys(self::LABELS) as $reason) {
            if (! filter_var($attributes[self::column($reason)] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $reasons[] = self::describe($reason, $conversation);
        }

        return $reasons;
    }

    /**
     * One reason, for a pill: its key and label, and for a waiting guest how
     * long they have waited.
     *
     * @return array<string, mixed>
     */
    public static function describe(string $reason, Conversation $conversation): array
    {
        $entry = ['key' => $reason, 'label' => self::LABELS[$reason] ?? $reason];

        if ($reason === self::WAITING && $conversation->last_inbound_at !== null) {
            $entry['since'] = $conversation->last_inbound_at->toIso8601String();
            $entry['minutes'] = (int) $conversation->last_inbound_at->diffInMinutes(now());
        }

        if ($reason === self::NEEDS_HELP && $conversation->needs_human_at !== null) {
            $entry['since'] = $conversation->needs_human_at->toIso8601String();
        }

        return $entry;
    }

    /**
     * The guest spoke last and nobody has replied (as
     * {@see Conversation::scopeAwaitingReply()} says it).
     */
    public static function awaitingSql(): string
    {
        return '(conversations.last_inbound_at IS NOT NULL AND (conversations.last_outbound_at IS NULL'
            .' OR conversations.last_inbound_at > conversations.last_outbound_at))';
    }

    /**
     * Whether a booking's arrival details have gone to the guest, as SQL on
     * the column holding the booking's id.
     *
     * The rule, which is the most reliable signal Habitat has: a message in
     * any of the booking's conversations that went out (outbound, not a note,
     * not failed, not a simulated delivery) and was written from a template
     * carrying the door code or the arrival instructions — sent from the
     * template directly, by an automation, or as a scheduled template message
     * (a scheduled message that was sent, from such a template). Door codes
     * are encrypted, so a code typed into a reply by hand cannot be
     * recognised; the sidebar says so.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function arrivalDetailsSentSql(string $reservationColumn): array
    {
        [$direct, $scheduled, $bindings] = self::arrivalSources($reservationColumn);

        return ['(EXISTS (SELECT 1 '.$direct.') OR EXISTS (SELECT 1 '.$scheduled.'))', $bindings];
    }

    /**
     * When a booking's arrival details first went out by the same rule as
     * {@see arrivalDetailsSentSql()}, as a scalar SQL expression (null when
     * they have not).
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function arrivalDetailsSentAtSql(string $reservationColumn): array
    {
        [$direct, $scheduled, $bindings] = self::arrivalSources($reservationColumn);

        return [
            'LEAST((SELECT MIN(COALESCE(arrival_m.sent_at, arrival_m.created_at)) '.$direct.'),'
                .' (SELECT MIN(COALESCE(arrival_s.sent_at, arrival_sm.sent_at, arrival_sm.created_at)) '.$scheduled.'))',
            $bindings,
        ];
    }

    /**
     * The two places an arrival message can be found: a message sent from
     * such a template, and a sent scheduled message queued from one. Each as
     * "FROM … WHERE …", with the bindings for both.
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private static function arrivalSources(string $reservationColumn): array
    {
        $carries = '(%1$s.body LIKE ? OR %1$s.body LIKE ?)';
        $patterns = array_map(
            fn (string $placeholder): string => '%'.addcslashes($placeholder, '%_\\').'%',
            self::ARRIVAL_PLACEHOLDERS,
        );
        $went = "%1\$s.direction = 'outbound' AND %1\$s.is_internal_note = false AND %1\$s.failed_at IS NULL"
            ." AND %1\$s.status <> 'failed' AND (%1\$s.metadata->'delivery'->>'simulated') IS DISTINCT FROM 'true'";

        $direct = 'FROM messages arrival_m'
            .' JOIN conversations arrival_c ON arrival_c.id = arrival_m.conversation_id'
            .' JOIN message_templates arrival_t ON arrival_t.id = arrival_m.template_id'
            .' WHERE arrival_c.reservation_id = '.$reservationColumn
            .' AND '.sprintf($went, 'arrival_m')
            .' AND '.sprintf($carries, 'arrival_t');

        $scheduled = 'FROM scheduled_messages arrival_s'
            .' JOIN messages arrival_sm ON arrival_sm.id = arrival_s.message_id'
            .' JOIN message_templates arrival_st ON arrival_st.id = arrival_s.message_template_id'
            .' WHERE arrival_s.reservation_id = '.$reservationColumn
            ." AND arrival_s.status = 'sent'"
            .' AND '.sprintf($went, 'arrival_sm')
            .' AND '.sprintf($carries, 'arrival_st');

        return [$direct, $scheduled, [...$patterns, ...$patterns]];
    }

    private static function column(string $reason): string
    {
        return 'attention_'.$reason;
    }
}
