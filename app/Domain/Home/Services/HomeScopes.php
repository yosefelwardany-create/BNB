<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\HomeScope;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationAlterationRequest;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who a message is for, checked against what the person may see now.
 *
 * The only place a {@see HomeScope} is made, so a property from another
 * account, or one this person was limited away from a minute ago, cannot get
 * into a conversation whatever the browser sends.
 */
class HomeScopes
{
    /** The most agents one group, or one decision, may have. */
    public const MAX = 200;

    public function __construct(private readonly AccessControl $access) {}

    /**
     * Every property the person may see, archived ones aside: what Habitat
     * itself can look at.
     *
     * @return Collection<int, Property>
     */
    public function visible(User $user): Collection
    {
        return Property::query()
            ->visibleTo($this->access->restrictedPropertyIds($user))
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<string>  $propertyIds
     * @param  array{type?: mixed, id?: mixed, label?: mixed}|null  $record
     *
     * @throws ValidationException
     */
    public function make(User $user, string $mode, array $propertyIds = [], ?array $record = null): HomeScope
    {
        if ($mode === HomeScope::HABITAT) {
            $scope = new HomeScope($mode, $this->visible($user));

            return new HomeScope($mode, $scope->properties, $this->record($user, $scope, $record));
        }

        $chosen = $this->chosen($user, $propertyIds);

        if ($mode === HomeScope::AGENT && $chosen->count() !== 1) {
            throw ValidationException::withMessages(['property_ids' => 'Choose one agent to talk to.']);
        }

        // A group of one is that one agent.
        $mode = $chosen->count() === 1 ? HomeScope::AGENT : HomeScope::GROUP;
        $scope = new HomeScope($mode, $chosen);

        return new HomeScope($mode, $chosen, $this->record($user, $scope, $record));
    }

    /**
     * The focus as it was left, or Habitat when it no longer stands: an agent
     * the person lost sight of is not somewhere to be returned to.
     *
     * @param  array<string, mixed>|null  $focus
     */
    public function restore(User $user, ?array $focus): HomeScope
    {
        $mode = (string) ($focus['mode'] ?? HomeScope::HABITAT);
        $ids = array_values(array_filter((array) ($focus['property_ids'] ?? []), 'is_string'));

        if (in_array($mode, [HomeScope::AGENT, HomeScope::GROUP], true) && $ids !== []) {
            $still = $this->visible($user)->whereIn('id', $ids)->values();

            if ($still->isNotEmpty()) {
                $mode = $still->count() === 1 ? HomeScope::AGENT : HomeScope::GROUP;
                $scope = new HomeScope($mode, $still);

                return new HomeScope($mode, $still, $this->recordOrNull($user, $scope, $focus['record'] ?? null));
            }
        }

        return new HomeScope(HomeScope::HABITAT, $this->visible($user));
    }

    /**
     * Properties picked for a decision, each one the person may see.
     *
     * @param  list<string>  $propertyIds
     * @return Collection<int, Property>
     */
    public function chosen(User $user, array $propertyIds): Collection
    {
        $ids = array_values(array_unique(array_filter($propertyIds, static fn (mixed $id): bool => is_string($id) && $id !== '')));

        if ($ids === []) {
            throw ValidationException::withMessages(['property_ids' => 'Choose at least one agent.']);
        }

        if (count($ids) > self::MAX) {
            throw ValidationException::withMessages(['property_ids' => 'Choose at most '.self::MAX.' agents at once.']);
        }

        $found = $this->visible($user)->whereIn('id', $ids)->values();

        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages(['property_ids' => 'Some of those agents are not ones you can choose.']);
        }

        return $found;
    }

    /** @param  array<string, mixed>|null  $record */
    private function record(User $user, HomeScope $scope, ?array $record): ?HomeRecord
    {
        if ($record === null) {
            return null;
        }

        return $this->recordOrNull($user, $scope, $record) ?? throw ValidationException::withMessages([
            'record' => 'That is no longer available to you here. Pick it again.',
        ]);
    }

    /**
     * The record looked up again, inside the scope and behind the permission
     * its own screen needs. Its label is written here, never taken from the
     * browser.
     *
     * @param  array<string, mixed>|null  $record
     */
    private function recordOrNull(User $user, HomeScope $scope, mixed $record): ?HomeRecord
    {
        if (! is_array($record)) {
            return null;
        }

        $type = (string) ($record['type'] ?? '');
        $id = (string) ($record['id'] ?? '');
        $may = fn (string ...$permissions): bool => $this->access->allowsAny($user, $permissions);

        return match ($type) {
            HomeRecord::CONVERSATION => $may('messages.view') ? $this->conversation($scope, $id) : null,
            HomeRecord::RESERVATION => $may('reservations.view') ? $this->reservation($scope, $id) : null,
            HomeRecord::PHOTO_CHECK => $may('inspections.manage', 'inspections.perform') ? $this->photoCheck($scope, $id) : null,
            HomeRecord::CHANGE_REQUEST => $may('reservations.view') ? $this->changeRequest($scope, $id) : null,
            HomeRecord::SETTING => HomeSettings::isKnown($id) ? new HomeRecord($type, $id, HomeSettings::label($id)) : null,
            default => null,
        };
    }

    private function conversation(HomeScope $scope, string $id): ?HomeRecord
    {
        $found = Conversation::query()->with('guest')->whereKey($id)->first();

        // A thread on no property belongs to Habitat only, never to an agent.
        if ($found === null || ($found->property_id === null ? ! $scope->isHabitat() : ! in_array($found->property_id, $scope->ids(), true))) {
            return null;
        }

        return new HomeRecord(HomeRecord::CONVERSATION, $id, $found->displayTitle());
    }

    private function reservation(HomeScope $scope, string $id): ?HomeRecord
    {
        $found = Reservation::query()->with('guest')->whereIn('property_id', $scope->ids())->whereKey($id)->first();

        return $found === null ? null : new HomeRecord(
            HomeRecord::RESERVATION,
            $id,
            trim(($found->guest?->display_name ?? 'Booking').' · '.$found->confirmation_code, ' ·'),
        );
    }

    private function photoCheck(HomeScope $scope, string $id): ?HomeRecord
    {
        $found = PhotoCheck::query()->with('property')->whereIn('property_id', $scope->ids())->whereKey($id)->first();

        return $found === null ? null : new HomeRecord(HomeRecord::PHOTO_CHECK, $id, 'Photo check at '.$found->property->displayName());
    }

    private function changeRequest(HomeScope $scope, string $id): ?HomeRecord
    {
        $found = ReservationAlterationRequest::query()->with('reservation.guest')->whereKey($id)
            ->whereHas('reservation', fn ($query) => $query->whereIn('property_id', $scope->ids()))->first();

        return $found === null ? null : new HomeRecord(
            HomeRecord::CHANGE_REQUEST,
            $id,
            'Change for '.($found->reservation?->guest?->display_name ?? 'a guest'),
        );
    }
}
