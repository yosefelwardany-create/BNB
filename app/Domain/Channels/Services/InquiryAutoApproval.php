<?php

declare(strict_types=1);

namespace App\Domain\Channels\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Availability\DataObjects\AvailabilityRequest;
use App\Domain\Availability\Services\AvailabilityEngine;
use App\Domain\Channels\Jobs\PreapproveInquiryAutomatically;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Exceptions\AdjustmentRefusedException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * The property's agent pre-approving Airbnb inquiries on its own.
 *
 * Off for every property until a person switches it on, and never while the
 * agent itself is switched off. Recorded like automatic replies: who switched
 * it on and from when (`settings.agent.auto_preapprove_since` /
 * `_authorized_by`). It then pre-approves, through Channex, an inquiry that:
 *
 *  - arrived after it was switched on, and after Habitat started acting on
 *    channel messages ({@see GoLive}) — switching it on is not a request to
 *    answer the property's history;
 *  - came through Channex, which can pre-approve (Hostex cannot);
 *  - is still an inquiry nobody has answered;
 *  - asks for nights Habitat's own calendar can sell: none booked, blocked
 *    or closed, and a stay the room's minimum and maximum (and its other
 *    rules) allow — read by the same {@see AvailabilityEngine} a booking is.
 *
 * Only ever a pre-approval: a special offer names a price and cannot be
 * withdrawn, so it stays a person's decision. An inquiry the agent would not
 * pre-approve is left for a person, with why, on the inquiry, in the agent's
 * activity and in the bell. Each inquiry is looked at once, claimed under a
 * row lock, and the answer itself goes under {@see InquiryAnswers::lock()},
 * so a redelivery, a second worker or a person answering at the same moment
 * never pre-approves it twice.
 */
class InquiryAutoApproval
{
    /** On the inquiry: what the agent made of it. */
    public const META = 'inquiry_auto_approval';

    public const ENABLED = 'auto_preapprove_inquiries';

    public const SINCE = 'auto_preapprove_since';

    public const AUTHORIZED_BY = 'auto_preapprove_authorized_by';

    public function __construct(
        private readonly InquiryAnswers $answers,
        private readonly AvailabilityEngine $availability,
        private readonly ChannelAdapterRegistry $adapters,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
    ) {}

    // ------------------------------------------------------------------
    // The setting
    // ------------------------------------------------------------------

    /**
     * The switch as the Agents page shows it.
     *
     * @return array{enabled: bool, since: string|null, authorized_by: array{id: string, name: string}|null, supported: bool, unsupported_reason: string|null}
     */
    public function describe(Property $property): array
    {
        $agent = $this->agentSettings($property);
        $by = is_string($agent[self::AUTHORIZED_BY] ?? null) ? User::query()->find($agent[self::AUTHORIZED_BY]) : null;
        $unsupported = $this->unsupported($property);

        return [
            'enabled' => $this->enabledFor($property),
            'since' => is_string($agent[self::SINCE] ?? null) ? $agent[self::SINCE] : null,
            'authorized_by' => $by === null ? null : ['id' => $by->getKey(), 'name' => $by->name],
            'supported' => $unsupported === null,
            'unsupported_reason' => $unsupported,
        ];
    }

    /**
     * Switch it on or off as this person, or say plainly why not.
     *
     * @throws AuthorizationException
     * @throws AdjustmentRefusedException
     */
    public function switch(User $user, Property $property, bool $on): void
    {
        Gate::forUser($user)->authorize('update', $property);

        if ($on) {
            // It answers guests on Airbnb, so whoever switches it on must be
            // somebody who could pre-approve by hand.
            if (! $this->access->allows($user, 'messages.send', $property->organization_id)) {
                throw new AuthorizationException('Letting the agent pre-approve inquiries needs permission to message guests.');
            }

            $reason = $this->unsupported($property);
            if ($reason !== null) {
                throw new AdjustmentRefusedException($reason);
            }
        }

        $settings = is_array($property->settings) ? $property->settings : [];
        $agent = is_array($settings['agent'] ?? null) ? $settings['agent'] : [];

        if ($on && ! empty($agent[self::ENABLED])) {
            return;
        }

        $settings['agent'] = [...$agent,
            self::ENABLED => $on,
            self::SINCE => $on ? now()->toISOString() : null,
            self::AUTHORIZED_BY => $on ? $user->getKey() : null,
        ];

        // Through the model, so it lands in the audit trail like any other
        // change to a property.
        $property->settings = $settings;
        $property->save();
    }

    /**
     * Why this property's inquiries cannot be pre-approved from Habitat, or
     * null when they can: only those that come through Channex can.
     */
    public function unsupported(Property $property): ?string
    {
        $channels = ChannelListing::query()
            ->where('channel_listings.property_id', $property->getKey())
            ->join('channel_accounts', 'channel_accounts.id', '=', 'channel_listings.channel_account_id')
            ->distinct()
            ->pluck('channel_accounts.channel')
            ->all();

        return $this->unsupportedOn($property, $channels);
    }

    /**
     * {@see unsupported()} for many properties in one query, for a screen
     * that lists every agent.
     *
     * @param  iterable<Property>  $properties
     * @return array<string, string|null> property id => why not, or null
     */
    public function unsupportedForMany(iterable $properties): array
    {
        $byId = [];
        foreach ($properties as $property) {
            $byId[$property->getKey()] = $property;
        }

        if ($byId === []) {
            return [];
        }

        $channels = ChannelListing::query()
            ->whereIn('channel_listings.property_id', array_keys($byId))
            ->join('channel_accounts', 'channel_accounts.id', '=', 'channel_listings.channel_account_id')
            ->distinct()
            ->get(['channel_listings.property_id', 'channel_accounts.channel'])
            ->groupBy('property_id')
            ->map(static fn ($rows): array => $rows->pluck('channel')->all());

        $reasons = [];
        foreach ($byId as $id => $property) {
            $reasons[$id] = $this->unsupportedOn($property, $channels->get($id, []));
        }

        return $reasons;
    }

    /**
     * @param  list<string>  $channels  The channels the property's listings come through.
     */
    private function unsupportedOn(Property $property, array $channels): ?string
    {
        if (in_array('channex', $channels, true) && $this->adapters->has('channex')
            && $this->adapters->make('channex')->supports(ChannelAdapterInterface::CAPABILITY_ANSWER_INQUIRIES)) {
            return null;
        }

        if (in_array('hostex', $channels, true) || isset($property->settings['hostex'])) {
            return 'This property’s Airbnb inquiries come through Hostex, which cannot pre-approve from Habitat. Answer them on Airbnb.';
        }

        return 'This property is not connected through Channex, so Habitat has no Airbnb inquiries to pre-approve for it.';
    }

    public function enabledFor(Property $property): bool
    {
        $agent = $this->agentSettings($property);

        return ($agent[self::ENABLED] ?? false) === true && is_string($agent[self::SINCE] ?? null);
    }

    // ------------------------------------------------------------------
    // An inquiry arriving
    // ------------------------------------------------------------------

    /**
     * Offer a new inquiry to the agent, in the background, if its property
     * asks for that. Safe to call for any reservation: everything is checked
     * again when the job runs.
     */
    public function consider(Reservation $reservation): void
    {
        $reservation->loadMissing('property');

        if ($reservation->status === ReservationStatus::Inquiry && $reservation->property !== null && $this->enabledFor($reservation->property)) {
            PreapproveInquiryAutomatically::dispatch($reservation->getKey(), $reservation->organization_id)->afterCommit();
        }
    }

    /**
     * Look at an inquiry once: pre-approve it, or leave it for a person with
     * why. The caller holds {@see InquiryAnswers::lock()}.
     *
     * @return string|null what happened: preapproved, skipped or failed; null
     *                     when there was nothing for the agent to do
     */
    public function handle(Reservation $reservation): ?string
    {
        $reservation->refresh()->load(['property', 'listing', 'guest', 'channelAccount']);
        $property = $reservation->property;

        if ($property === null || ! $this->applies($reservation, $property)) {
            return null;
        }

        // Claimed before anything is sent, so it is looked at once.
        $claimed = DB::transaction(function () use ($reservation): bool {
            $row = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->first();

            if ($row === null || isset($row->source_metadata[self::META]) || isset($row->source_metadata[InquiryAnswers::META])
                || $row->status !== ReservationStatus::Inquiry) {
                return false;
            }

            $row->forceFill(['source_metadata' => [...($row->source_metadata ?? []), self::META => [
                'status' => 'considering', 'at' => now()->toIso8601String(),
            ]]])->save();

            return true;
        });

        if (! $claimed) {
            return null;
        }

        $reservation->refresh();
        $agentName = AgentBrief::fromSettings($property->settings)->botName ?? 'The agent';
        $authorizer = $this->authorizer($property);
        $reasons = $authorizer === null
            ? ['The person who switched this on can no longer message guests for this property; someone who can must switch it on again.']
            : $this->obstacles($reservation, $property);

        if ($reasons !== []) {
            $this->settle($reservation, 'skipped', $reasons);
            $this->record($reservation, $agentName, 'skipped', $reasons);

            return 'skipped';
        }

        try {
            $this->answers->preapproveForAgent($reservation, $authorizer, $agentName);
        } catch (AdjustmentRefusedException $e) {
            $reservation->refresh();

            // A person answered it first: nothing is wrong, and nothing to say.
            if ($reservation->status !== ReservationStatus::Inquiry || isset($reservation->source_metadata[InquiryAnswers::META])) {
                $this->settle($reservation, 'answered', []);

                return null;
            }

            $this->settle($reservation, 'failed', [$e->getMessage()]);
            $this->record($reservation, $agentName, 'failed', [$e->getMessage()]);

            return 'failed';
        } catch (Throwable $e) {
            $reason = 'The pre-approval could not be sent: '.Str::limit($e->getMessage(), 300);
            $this->settle($reservation, 'failed', [$reason]);
            $this->record($reservation, $agentName, 'failed', [$reason]);

            return 'failed';
        }

        $this->settle($reservation->refresh(), 'preapproved', []);
        $this->record($reservation, $agentName, 'preapproved', []);

        return 'preapproved';
    }

    /**
     * Whether this inquiry is one the agent was asked to look at at all.
     * Nothing is recorded for one that is not: it is simply not the agent's.
     */
    private function applies(Reservation $reservation, Property $property): bool
    {
        // An agent switched off acts on nothing, this included.
        if (! $this->enabledFor($property) || ! AgentBrief::fromSettings($property->settings)->enabled
            || $reservation->status !== ReservationStatus::Inquiry
            || $reservation->source !== 'channex' || isset($reservation->source_metadata[InquiryAnswers::META])) {
            return false;
        }

        $arrived = $reservation->booked_at ?? $reservation->created_at;
        $since = CarbonImmutable::parse((string) $this->agentSettings($property)[self::SINCE]);

        return $arrived !== null && $arrived->greaterThanOrEqualTo($since) && $arrived->greaterThanOrEqualTo(GoLive::at());
    }

    /**
     * Why a person should answer this one: whatever Channex will not take,
     * then whatever Habitat's calendar says about the stay.
     *
     * @return list<string>
     */
    private function obstacles(Reservation $reservation, Property $property): array
    {
        $refusal = $this->answers->cannotAnswer($reservation, InquiryAnswers::PREAPPROVAL);

        if ($refusal !== null) {
            return [$refusal];
        }

        if ($reservation->listing === null || $reservation->check_in_date === null || $reservation->check_out_date === null) {
            return ['The inquiry is not on a room here with dates, so its nights cannot be checked.'];
        }

        $result = $this->availability->check(new AvailabilityRequest(
            property: $property,
            checkIn: CarbonImmutable::parse($reservation->check_in_date->toDateString()),
            checkOut: CarbonImmutable::parse($reservation->check_out_date->toDateString()),
            listing: $reservation->listing,
            // As a booking of this room would be checked.
            unitTypeId: $reservation->listing->unit_type_id,
            guests: max(1, (int) $reservation->adults + (int) $reservation->children),
            ignoreReservationId: $reservation->getKey(),
        ));

        return $result->isAvailable ? [] : array_values($result->reasons);
    }

    /**
     * The person whose switch the agent answers on, while they still could
     * pre-approve by hand. Null when they no longer can.
     */
    private function authorizer(Property $property): ?User
    {
        $user = User::query()->find($this->agentSettings($property)[self::AUTHORIZED_BY] ?? null);
        $this->access->flushMemo();

        if ($user === null || ! $user->isActive() || ! Gate::forUser($user)->allows('update', $property)
            || ! $this->access->allows($user, 'messages.send', $property->organization_id)) {
            return null;
        }

        return $user;
    }

    /**
     * @param  list<string>  $reasons
     */
    private function settle(Reservation $reservation, string $status, array $reasons): void
    {
        $reservation->forceFill(['source_metadata' => [...($reservation->source_metadata ?? []), self::META => array_filter([
            'status' => $status,
            'reasons' => $reasons === [] ? null : $reasons,
            'at' => now()->toIso8601String(),
        ], static fn (mixed $value): bool => $value !== null)]])->save();
    }

    /**
     * The agent's activity, and the bell, like its other actions: a
     * pre-approval reached a guest on its own; one left for a person needs
     * somebody.
     *
     * @param  list<string>  $reasons
     */
    private function record(Reservation $reservation, string $agentName, string $outcome, array $reasons): void
    {
        $guest = $reservation->guest?->display_name ?? $reservation->guest?->first_name ?? 'a guest';
        $stay = sprintf('%s–%s', $reservation->check_in_date?->format('j M'), $reservation->check_out_date?->format('j M Y'));
        $why = implode(' ', $reasons);
        $conversationId = Conversation::query()->where('reservation_id', $reservation->getKey())->orderByDesc('last_message_at')->value('id');

        [$kind, $summary, $type, $title, $priority, $icon] = match ($outcome) {
            'preapproved' => [AgentActivity::KIND_ACTED, "Pre-approved {$guest}’s inquiry for {$stay}.",
                'agent.preapproved', "{$agentName} pre-approved {$guest}’s inquiry", 'normal', 'bot'],
            'skipped' => [AgentActivity::KIND_HELD, "Left {$guest}’s inquiry for {$stay} for a person: {$why}",
                'agent.inquiry_held', "{$agentName} left {$guest}’s inquiry for you", 'normal', 'help-circle'],
            default => [AgentActivity::KIND_FAILED, "Could not pre-approve {$guest}’s inquiry for {$stay}: {$why}",
                'agent.failed', "{$agentName} could not pre-approve {$guest}’s inquiry", 'high', 'alert-triangle'],
        };

        AgentActivity::record([
            'organization_id' => $reservation->organization_id,
            'property_id' => $reservation->property_id,
            'reservation_id' => $reservation->getKey(),
            'conversation_id' => $conversationId,
            'kind' => $kind,
            'summary' => Str::limit($summary, 480),
            'detail' => array_filter(['action' => 'preapprove_inquiry', 'outcome' => $outcome, 'reasons' => $reasons === [] ? null : $reasons]),
            'agent_name' => $agentName,
            'is_autonomous' => true,
        ]);

        $this->notifier->notifyPermissionHolders(
            organizationId: $reservation->organization_id,
            permission: 'messages.view',
            type: $type,
            title: $title,
            body: $outcome === 'preapproved'
                ? sprintf('%s, %s. The guest can now book those dates at the listed price.', $reservation->property?->name ?? 'The property', $stay)
                : sprintf('%s, %s. %s', $reservation->property?->name ?? 'The property', $stay, $why),
            subject: $reservation,
            url: $conversationId === null ? '/reservations' : '/inbox?conversation='.$conversationId,
            priority: $priority,
            icon: $icon,
            data: [
                'property_id' => $reservation->property_id,
                'property_name' => $reservation->property?->name,
                'reservation_id' => $reservation->getKey(),
                'conversation_id' => $conversationId,
                'status' => $outcome,
                'reasons' => $reasons,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function agentSettings(Property $property): array
    {
        $agent = is_array($property->settings) ? ($property->settings['agent'] ?? null) : null;

        return is_array($agent) ? $agent : [];
    }
}
