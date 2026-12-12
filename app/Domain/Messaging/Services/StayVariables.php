<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use App\Domain\Agents\Services\PropertyKnowledge;
use App\Domain\Locks\Models\AccessCode;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Policies\PropertyPolicy;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Facades\Gate;

/**
 * The short, bare variables a snippet or a stay message reaches for:
 * `{{ unit_name }}`, `{{ wifi_name }}`, `{{ wifi_password }}`,
 * `{{ door_code }}`, `{{ parking }}`, `{{ checkin_time }}` and
 * `{{ checkout_time }}`.
 *
 * Each is worked out for one booking, from the most particular place that
 * has it: the booked unit before the property, the booking's own arrival
 * time before the property's, the code issued for this stay by a smart lock
 * before the property's door code.
 *
 * A variable that cannot be filled is not filled with something else and is
 * not filled with nothing. It is reported, with the reason in words, so the
 * composer can show the person what is missing and a scheduled message is
 * not sent with a hole in it. In particular `{{ door_code }}` obeys the same
 * rule the guest agent does ({@see PropertyKnowledge::reasonsToWithhold()}):
 * a booking that is not confirmed, not paid, or more than a day from arrival
 * does not get the code filled in.
 */
class StayVariables
{
    /** The bare names, in the order the picker shows them. */
    public const NAMES = ['unit_name', 'wifi_name', 'wifi_password', 'door_code', 'parking', 'checkin_time', 'checkout_time'];

    /**
     * Access details: what the property screen shows only to somebody who
     * may see them ({@see PropertyPolicy::viewAccessDetails()}),
     * so the composer fills them in only for the same people.
     */
    public const SECRETS = [
        'wifi_name', 'wifi_password', 'door_code',
        'property.wifi_network', 'property.wifi_password', 'property.door_code',
    ];

    public const SOURCE_LOCK = 'lock';

    public const SOURCE_PROPERTY = 'property';

    public function __construct(
        private readonly PropertyKnowledge $knowledge,
        private readonly AccessControl $access,
    ) {}

    /**
     * What each variable is for this booking, and why any is not.
     *
     * @return array{values: array<string, string>, reasons: array<string, string>, door_code_source: string|null}
     */
    public function resolve(?Reservation $reservation, ?Property $property = null): array
    {
        $property ??= $reservation?->property;

        if ($property === null) {
            return [
                'values' => [],
                'reasons' => array_fill_keys(self::NAMES, 'This conversation is not on a property yet, so there is nothing to fill this from.'),
                'door_code_source' => null,
            ];
        }

        $values = ['unit_name' => $this->unitName($reservation, $property)];
        $reasons = [];

        $network = trim((string) $property->wifi_network);
        $password = trim((string) $property->wifi_password);

        if ($network !== '') {
            $values['wifi_name'] = $network;
        } else {
            $reasons['wifi_name'] = 'No Wi-Fi network is recorded for this property.';
        }

        if ($password !== '') {
            $values['wifi_password'] = $password;
        } else {
            $reasons['wifi_password'] = 'No Wi-Fi password is recorded for this property.';
        }

        $parking = trim((string) $property->parking_instructions);

        if ($parking !== '') {
            $values['parking'] = $parking;
        } else {
            $reasons['parking'] = 'No parking instructions are written for this property.';
        }

        $values['checkin_time'] = $this->clock($reservation?->check_in_time ?? $property->check_in_time, '15:00');
        $values['checkout_time'] = $this->clock($reservation?->check_out_time ?? $property->check_out_time, '11:00');

        [$code, $why, $source] = $this->doorCode($reservation, $property);

        if ($code !== null) {
            $values['door_code'] = $code;
        } else {
            $reasons['door_code'] = (string) $why;
        }

        return ['values' => $values, 'reasons' => $reasons, 'door_code_source' => $source];
    }

    /**
     * Take out what this person may not read, saying why.
     *
     * Access details need the property permission the property screen asks
     * for; a code issued by a smart lock needs the one that reveals lock codes
     * (`locks.manage`), because that is the only place it is shown in full.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $reasons
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public function hideFrom(User $viewer, ?Property $property, array $values, array $reasons, ?string $doorCodeSource): array
    {
        $seesAccess = $property !== null && Gate::forUser($viewer)->allows('viewAccessDetails', $property);

        foreach (self::SECRETS as $name) {
            if (! $seesAccess && array_key_exists($name, $values)) {
                unset($values[$name]);
                $reasons[$name] = 'Your login cannot see this property\'s access details (Wi-Fi and door code), so it was not filled in.';
            }
        }

        if ($doorCodeSource === self::SOURCE_LOCK && isset($values['door_code'])
            && ! $this->access->allows($viewer, 'locks.manage')) {
            unset($values['door_code']);
            $reasons['door_code'] = 'This booking has a code issued by a smart lock, which only people who manage locks can see.';
        }

        return [$values, $reasons];
    }

    /**
     * The booked unit's name, then the listing's title, then the property's
     * name. A listing's own `name` is an internal label ("Primary listing")
     * and never reaches a guest.
     */
    private function unitName(?Reservation $reservation, Property $property): string
    {
        $unit = $reservation?->unit_id === null ? null : $reservation->unit;

        if ($unit !== null && trim((string) $unit->name) !== '') {
            return trim((string) $unit->name);
        }

        $listing = $reservation?->listing_id === null ? null : $reservation->listing;

        if ($listing !== null && trim((string) $listing->title) !== '') {
            return trim((string) $listing->title);
        }

        return (string) $property->name;
    }

    /**
     * The door code for this stay, or why there is none to give.
     *
     * @return array{0: string|null, 1: string|null, 2: string|null} code, reason, where it came from
     */
    private function doorCode(?Reservation $reservation, Property $property): array
    {
        $withheld = $this->knowledge->reasonsToWithhold($reservation);

        if ($withheld !== []) {
            return [null, 'Arrival details are withheld for this booking: '.implode(' ', $withheld), null];
        }

        /** @var Reservation $reservation reasonsToWithhold() refuses a missing booking */
        $codes = AccessCode::query()
            ->where('reservation_id', $reservation->getKey())
            ->where('purpose', AccessCode::GUEST)
            // A simulated code opens no door: never handed to a guest.
            ->where('is_simulated', false)
            ->with('lock:id,name,location')
            ->orderBy('valid_from')
            ->get();

        $live = $codes->filter(fn (AccessCode $code): bool => $code->status === AccessCode::ACTIVE && ! $code->hasExpired())->values();

        if ($live->isNotEmpty()) {
            $value = $live->count() === 1
                ? (string) $live->first()->code
                : $live->map(fn (AccessCode $code): string => sprintf('%s (%s)', $code->code, $code->lock?->name ?? 'door'))->implode(', ');

            return [$value, null, self::SOURCE_LOCK];
        }

        if ($codes->contains(fn (AccessCode $code): bool => $code->status === AccessCode::PENDING)) {
            return [null, 'This booking\'s smart-lock code has not been issued yet.', null];
        }

        if ($codes->contains(fn (AccessCode $code): bool => $code->status === AccessCode::FAILED)) {
            return [null, 'This booking\'s smart-lock code could not be issued. Check Locks before giving a code.', null];
        }

        $code = trim((string) $property->door_code);

        if ($code === '') {
            return [null, 'No door code is recorded for this property.', null];
        }

        return [$code, null, self::SOURCE_PROPERTY];
    }

    /** "16:00" from a time column, which arrives as "16:00:00" or a moment. */
    private function clock(mixed $time, string $fallback): string
    {
        if ($time instanceof \DateTimeInterface) {
            return $time->format('H:i');
        }

        $time = trim((string) $time);

        return preg_match('/^(\d{1,2}):(\d{2})/', $time, $match) === 1
            ? sprintf('%02d:%s', (int) $match[1], $match[2])
            : $fallback;
    }
}
