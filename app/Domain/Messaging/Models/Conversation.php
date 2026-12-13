<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Guests\Models\Guest;
use App\Domain\Guests\Support\GuestName;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Support\ThreadTitle;
use App\Domain\Messaging\Support\ThreadTopics;
use App\Domain\Operations\Models\Team;
use App\Domain\Owners\Models\Owner;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasTags;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A thread with a guest, an owner or a vendor.
 *
 * Deliberately transport-agnostic: the same conversation can carry a message
 * that arrived through a channel's inbox, a reply sent by email and a note
 * added by a colleague. An operator should not have to look in three places
 * for one exchange.
 *
 * Response-time fields are maintained as messages arrive rather than computed
 * on read, because "which guests are waiting" is the inbox's primary sort and
 * must not require aggregating every message on every page load.
 */
class Conversation extends BaseModel
{
    use BelongsToOrganization, HasFactory, HasTags;

    public const STATUS_OPEN = 'open';

    public const STATUS_SNOOZED = 'snoozed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'organization_id', 'reservation_id', 'guest_id', 'owner_id',
        'property_id', 'listing_id', 'subject', 'participant_type',
        'status', 'priority', 'assigned_to_id', 'team_id',
        'channel', 'channel_account_id', 'external_thread_id', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'immutable_datetime',
            'last_inbound_at' => 'immutable_datetime',
            'last_outbound_at' => 'immutable_datetime',
            'first_response_at' => 'immutable_datetime',
            'snoozed_until' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'needs_human_at' => 'immutable_datetime',
            'metadata' => 'array',
            'topics' => 'array',
            'topic_reasons' => 'array',
            'topic_evidence' => 'array',
            'classified_at' => 'immutable_datetime',
            'agent_paused_at' => 'immutable_datetime',
            'agent_resumed_at' => 'immutable_datetime',
            'agent_resume_lifted' => 'array',
        ];
    }

    protected $attributes = [
        'status' => self::STATUS_OPEN,
        'priority' => 'normal',
        'participant_type' => 'guest',
        'unread_count' => 0,
        'messages_count' => 0,
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderByRaw('COALESCE(sent_at, created_at)')->orderBy('id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** Who paused the agent for this guest by hand, while it is paused so. */
    public function agentPausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_paused_by_id');
    }

    /** Who last let the agent answer this guest again. */
    public function agentResumedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_resumed_by_id');
    }

    // ------------------------------------------------------------------
    // Scopes
    // ------------------------------------------------------------------

    /**
     * Threads that belong in the working inbox: open, or snoozed past their
     * wake time.
     */
    public function scopeInbox(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where('status', self::STATUS_OPEN)
                ->orWhere(fn (Builder $inner) => $inner
                    ->where('status', self::STATUS_SNOOZED)
                    ->where('snoozed_until', '<=', now()));
        });
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->where('unread_count', '>', 0);
    }

    /** Threads where the guest spoke last and nobody has replied. */
    public function scopeAwaitingReply(Builder $query): Builder
    {
        return $query->whereNotNull('last_inbound_at')
            ->where(function (Builder $q): void {
                $q->whereNull('last_outbound_at')
                    ->orWhereColumn('last_inbound_at', '>', 'last_outbound_at');
            });
    }

    /** Threads the agent handed to a person, not yet answered by one. */
    public function scopeNeedsHuman(Builder $query): Builder
    {
        return $query->whereNotNull('needs_human_at');
    }

    /** Threads still in play: not archived and not closed. */
    public function scopeNotFiled(Builder $query): Builder
    {
        return $query->whereNotIn('status', [self::STATUS_ARCHIVED, self::STATUS_CLOSED]);
    }

    /** Threads filed under a topic by the classifier (see ThreadTopics). */
    public function scopeWithTopic(Builder $query, string $topic): Builder
    {
        return $query->whereRaw('topics @> ?::jsonb', [json_encode([$topic])]);
    }

    /**
     * Pre-booking threads: an inquiry, a pre-approval or a quote. Read from
     * the reservation's status, so a thread stops being an inquiry the moment
     * it is booked.
     */
    public function scopeInquiries(Builder $query): Builder
    {
        return $query->whereHas('reservation', fn (Builder $booking) => $booking->whereIn('status', [
            ReservationStatus::Inquiry->value,
            ReservationStatus::PreApproved->value,
            ReservationStatus::Quote->value,
        ]));
    }

    /**
     * What needs a person now: handed over by the bot (it held or could not
     * send a reply, or could not tell which room a guest meant), or a money
     * claim or complaint that nobody has answered. The latter only from
     * `$since` (go-live) on: older threads are history.
     */
    public function scopeNeedsAttention(Builder $query, \DateTimeInterface $since): Builder
    {
        return $query->where(function (Builder $q) use ($since): void {
            $q->whereNotNull('needs_human_at')
                ->orWhere(fn (Builder $claims) => $claims
                    ->whereNotIn('status', [self::STATUS_ARCHIVED, self::STATUS_CLOSED])
                    ->awaitingReply()
                    ->where('last_inbound_at', '>=', CarbonImmutable::instance($since)->utc())
                    ->where(fn (Builder $topic) => $topic
                        ->whereRaw('topics @> ?::jsonb', [json_encode([ThreadTopics::MONEY_CLAIM])])
                        ->orWhereRaw('topics @> ?::jsonb', [json_encode([ThreadTopics::COMPLAINT])])));
        });
    }

    public function scopeAssignedTo(Builder $query, string $userId): Builder
    {
        return $query->where('assigned_to_id', $userId);
    }

    /**
     * "Currently hosting": threads whose booking is staying right now.
     *
     * The same rule as Reservation::inHouseOn and the dashboard's "staying
     * tonight": confirmed or checked in, arrived on or before today and leaving
     * after it. Cancelled, checked-out and future bookings, and inquiries, are
     * not. A guest on their check-out day has left, as everywhere else in
     * Habitat.
     *
     * "Today" is the property's own day (Property::localNow), so a guest in
     * Lisbon and one in Bogotá are each judged on their own calendar. The
     * properties' timezones are grouped by the date it is there now, which is
     * one or two dates in practice, so the query stays a handful of ranges. A
     * property whose timezone is not one PHP knows is read on `$fallbackZone`.
     */
    public function scopeCurrentlyHosting(Builder $query, ?\DateTimeInterface $now = null, string $fallbackZone = 'UTC'): Builder
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());
        $known = array_flip(timezone_identifiers_list());
        $fallbackZone = isset($known[$fallbackZone]) ? $fallbackZone : 'UTC';

        /** @var array<string, list<string>> $zonesByDate */
        $zonesByDate = [];

        foreach (Property::query()->whereNotNull('timezone')->distinct()->pluck('timezone') as $zone) {
            $zone = (string) $zone;
            $date = $now->setTimezone(isset($known[$zone]) ? $zone : $fallbackZone)->toDateString();
            $zonesByDate[$date][] = $zone;
        }

        // No property at all: nothing can be staying anywhere.
        if ($zonesByDate === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('reservation', fn (Builder $booking) => $booking
            ->whereIn('status', [ReservationStatus::Confirmed->value, ReservationStatus::CheckedIn->value])
            ->where(function (Builder $stays) use ($zonesByDate): void {
                foreach ($zonesByDate as $date => $zones) {
                    $stays->orWhere(fn (Builder $stay) => $stay
                        ->where('check_in_date', '<=', $date)
                        ->where('check_out_date', '>', $date)
                        ->whereHas('property', fn (Builder $property) => $property->whereIn('timezone', $zones)));
                }
            }));
    }

    // ------------------------------------------------------------------
    // Behaviour
    // ------------------------------------------------------------------

    public function isAwaitingReply(): bool
    {
        if ($this->last_inbound_at === null) {
            return false;
        }

        return $this->last_outbound_at === null
            || $this->last_inbound_at->greaterThan($this->last_outbound_at);
    }

    /**
     * How long a waiting guest has been waiting, in minutes.
     */
    public function minutesWaiting(): ?int
    {
        if (! $this->isAwaitingReply()) {
            return null;
        }

        return (int) $this->last_inbound_at->diffInMinutes(now());
    }

    /**
     * What the thread is called in the inbox: a subject somebody gave it, else
     * who it is with.
     *
     * The "Booking HB-…" subject the platform writes on a thread opened from a
     * booking, and a bare "Guest", are not names: the guest's own name wins
     * over them, and the internal code is shown only when no name exists at
     * all, as "Guest · HB-000036".
     */
    public function displayTitle(): string
    {
        $subject = trim((string) $this->subject);

        if ($subject !== '' && ! ThreadTitle::isBookingLabel($subject) && ! GuestName::isPlaceholder($subject)) {
            return $subject;
        }

        if ($this->participant_type === 'owner') {
            return $this->owner?->display_name ?? ($subject !== '' ? $subject : 'Owner');
        }

        // Loaded rather than lazily read: the inbox loads these up front, and
        // anywhere else this is one query for one title.
        if ($this->guest_id !== null) {
            $this->loadMissing('guest');
        }

        $name = $this->guest?->display_name;

        if (! GuestName::isPlaceholder($name)) {
            return trim((string) $name);
        }

        if ($this->reservation_id !== null) {
            $this->loadMissing('reservation');
        }

        return ThreadTitle::fallback($this->reservation?->confirmation_code);
    }
}
