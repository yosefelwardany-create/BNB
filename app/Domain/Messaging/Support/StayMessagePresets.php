<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Locks\Models\SmartLock;
use App\Domain\Messaging\Services\StayVariables;
use App\Domain\Properties\Models\Property;

/**
 * Three ready-made stay messages for the scheduled templates screen: the day
 * before arrival, the morning after check-in, and the evening before
 * check-out.
 *
 * Each is an ordinary scheduled template once made, timed with the same rule
 * every other one uses ({@see ScheduleTiming}) and created switched off:
 * making one sends nothing, and a person switches it on for a property after
 * the preview of who would get it, exactly as for a template written by hand.
 *
 * The suggested words use the Unit variables. A line about something the
 * property has not recorded — no Wi-Fi, no parking, no door code and no
 * smart lock — is left out of the text made for that property, so a new
 * template does not start with a gap the person has to notice. Whatever is
 * left still has to fill in for each booking ({@see StayVariables}),
 * and a scheduled message that cannot is not sent.
 */
final class StayMessagePresets
{
    /**
     * @return array<string, array{name: string, description: string, timing: array{anchor: string, offset_minutes: int, time: string|null, at: null}, lines: list<array{0: string, 1: string|null}>}>
     */
    public static function all(): array
    {
        return [
            'before_arrival' => [
                'name' => '24 hours before arrival',
                'description' => 'A day before the guest\'s arrival time: when to come, how to get in, the Wi-Fi and where to park.',
                'timing' => ['anchor' => ScheduleTiming::ANCHOR_CHECK_IN, 'offset_minutes' => -1440, 'time' => null, 'at' => null],
                'lines' => [
                    ['Hi {{ guest.first_name }}, we look forward to welcoming you to {{ unit_name }} tomorrow.', null],
                    ['Check-in is from {{ checkin_time }}.', null],
                    ['The door code is {{ door_code }}.', 'door'],
                    ['Wi-Fi: {{ wifi_name }} (password {{ wifi_password }}).', 'wifi'],
                    ['Parking: {{ parking }}', 'parking'],
                    ['Safe travels, and message us here if you need anything.', null],
                ],
            ],
            'morning_after_check_in' => [
                'name' => 'Morning after check-in',
                'description' => 'The day after check-in at 10:00, property time: a quick check that all is well.',
                'timing' => ['anchor' => ScheduleTiming::ANCHOR_CHECK_IN, 'offset_minutes' => 1440, 'time' => '10:00', 'at' => null],
                'lines' => [
                    ['Good morning {{ guest.first_name }}, we hope you slept well at {{ unit_name }}.', null],
                    ['In case you need it again, the Wi-Fi is {{ wifi_name }} and the password is {{ wifi_password }}.', 'wifi'],
                    ['Is everything as it should be? Reply here and we will sort out anything that is not.', null],
                ],
            ],
            'checkout_reminder' => [
                'name' => 'Checkout reminder',
                'description' => 'The evening before check-out at 18:00, property time: the time to leave by and what to do.',
                'timing' => ['anchor' => ScheduleTiming::ANCHOR_CHECK_OUT, 'offset_minutes' => -1440, 'time' => '18:00', 'at' => null],
                'lines' => [
                    ['Hi {{ guest.first_name }}, a quick reminder that check-out tomorrow is by {{ checkout_time }}.', null],
                    ['{{ property.check_out_instructions }}', 'check_out_instructions'],
                    ['Thank you for staying at {{ unit_name }}. Safe travels!', null],
                ],
            ],
        ];
    }

    /**
     * The presets as the screen lists them, with the full suggested text.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        $presets = [];

        foreach (self::all() as $key => $preset) {
            $presets[] = [
                'key' => $key,
                'name' => $preset['name'],
                'description' => $preset['description'],
                'timing' => $preset['timing'],
                'timing_label' => ScheduleTiming::fromArray($preset['timing'])->describe(),
                'body' => self::join(array_column($preset['lines'], 0)),
            ];
        }

        return $presets;
    }

    /**
     * The suggested text for one property, without the lines about things it
     * has not recorded.
     */
    public static function bodyFor(string $key, Property $property): string
    {
        $preset = self::all()[$key];
        $lines = [];

        foreach ($preset['lines'] as [$line, $needs]) {
            if ($needs === null || self::has($property, $needs)) {
                $lines[] = $line;
            }
        }

        return self::join($lines);
    }

    private static function has(Property $property, string $what): bool
    {
        return match ($what) {
            'wifi' => trim((string) $property->wifi_network) !== '' && trim((string) $property->wifi_password) !== '',
            'parking' => trim((string) $property->parking_instructions) !== '',
            'check_out_instructions' => trim((string) $property->check_out_instructions) !== '',
            // A smart lock issues a code per booking even with none recorded here.
            'door' => trim((string) $property->door_code) !== ''
                || SmartLock::query()->where('property_id', $property->getKey())->exists(),
            default => true,
        };
    }

    /**
     * @param  list<string>  $lines
     */
    private static function join(array $lines): string
    {
        // The greeting stands alone; the facts follow as one paragraph.
        $first = array_shift($lines);
        $last = count($lines) > 0 ? array_pop($lines) : null;

        return implode("\n\n", array_filter([
            $first,
            $lines === [] ? null : implode("\n", $lines),
            $last,
        ], static fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
