<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\Concerns;

use App\Domain\Guests\Models\Guest;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Services\TurnoverScheduler;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Bookings and their turnover cleans, made directly so a test controls the
 * dates relative to each property's own "today".
 *
 * Every name, address and number here is invented.
 */
trait BuildsTurnovers
{
    protected function propertyIn(Organization $organization, string $timezone, array $attributes = []): Property
    {
        return Property::factory()->active()->inTimezone($timezone)->create(array_merge([
            'organization_id' => $organization->getKey(),
            'internal_name' => null,
            'check_in_time' => '15:00',
            'check_out_time' => '11:00',
            'cleaning_duration_minutes' => 120,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function stay(Property $property, string $checkIn, string $checkOut, array $attributes = [], ?Guest $guest = null): Reservation
    {
        $guest ??= Guest::query()->create([
            'organization_id' => $property->organization_id,
            'first_name' => 'Sam',
            'last_name' => 'Rivers',
            'email' => 'sam.rivers.'.Str::lower(Str::random(5)).'@example.test',
            'phone' => '+351 912 345 678',
        ]);

        $nights = (int) CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse($checkOut));

        return Reservation::query()->create(array_merge([
            'organization_id' => $property->organization_id,
            'confirmation_code' => 'HB'.Str::upper(Str::random(8)),
            'property_id' => $property->getKey(),
            'guest_id' => $guest->getKey(),
            'status' => 'confirmed',
            'source' => 'direct',
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'nights' => $nights,
            'adults' => 2,
            'children' => 0,
            'currency' => 'EUR',
        ], $attributes));
    }

    protected function turnoverFor(Reservation $reservation): Task
    {
        $task = $this->app->make(TurnoverScheduler::class)->scheduleTurnover($reservation->fresh());

        return $task ?? Task::query()->where('generation_key', 'turnover:'.$reservation->getKey())->firstOrFail();
    }

    /** A property's own date, some days from its "now". */
    protected function localDate(Property $property, int $offset = 0): string
    {
        return $property->localNow()->addDays($offset)->toDateString();
    }
}
