<?php

declare(strict_types=1);

namespace App\Domain\Operations\CleanerPortal;

use App\Domain\Operations\Enums\TurnoverState;
use Carbon\CarbonImmutable;

/**
 * A made-up cleaner's day, for a host to see the portal before any cleaner
 * has work in it: a same-day turnover this morning, another clean this
 * afternoon and one tomorrow, with a checklist by room and items that ask
 * for a photo or a video.
 *
 * Built here, in code, from the clock alone. It never reads or writes the
 * database, and every place, name and code in it is invented and says so.
 */
final class SampleCleanerDay
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function list(string $timezone, string $from, string $to): array
    {
        return array_values(array_filter(
            array_map(static fn (array $turnover): array => self::card($turnover, $timezone), self::turnovers($timezone)),
            static fn (array $card): bool => $card['date'] >= $from && $card['date'] <= $to,
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function detail(string $timezone, string $id): ?array
    {
        foreach (self::turnovers($timezone) as $turnover) {
            if ($turnover['id'] === $id) {
                return array_replace(self::card($turnover, $timezone), self::details($turnover));
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function turnovers(string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $tomorrow = $today->addDay();

        return [
            [
                'id' => 'sample-1', 'reference' => 'SAMPLE-1', 'day' => $today,
                'name' => 'Harbour Loft (sample)', 'address' => '1 Example Quay, Sampletown',
                'notes' => 'Sample: key in the lockbox left of the door. Bring the van to bay 2.',
                'out' => '10:00', 'in' => '15:00', 'same_day' => true, 'estimate' => 240,
                'out_guest' => 'Alex', 'out_guests' => 2, 'in_guest' => 'Jamie', 'in_guests' => 3, 'nights' => 4,
                'prep' => [
                    ['kind' => 'extra_bed', 'which' => 'arrival', 'label' => 'Extra bed', 'text' => 'Extra bed requested'],
                    ['kind' => 'note', 'which' => 'arrival', 'label' => 'Guest request', 'text' => 'Extra towels for three, please.'],
                ],
                'state' => TurnoverState::InProgress, 'done' => 2,
            ],
            [
                'id' => 'sample-2', 'reference' => 'SAMPLE-2', 'day' => $today,
                'name' => 'Garden Studio (sample)', 'address' => '22 Sample Lane, Sampletown',
                'notes' => 'Sample: ring flat 2B, the concierge has the key.',
                'out' => '11:00', 'in' => null, 'same_day' => false, 'estimate' => 90,
                'out_guest' => 'Morgan', 'out_guests' => 1, 'in_guest' => null, 'in_guests' => null, 'nights' => 0,
                'prep' => [
                    ['kind' => 'pets', 'which' => 'departure', 'label' => 'Pets', 'text' => '1 pet stayed: check for hair and marks'],
                ],
                'state' => TurnoverState::Scheduled, 'done' => 0,
            ],
            [
                'id' => 'sample-3', 'reference' => 'SAMPLE-3', 'day' => $tomorrow,
                'name' => 'Hilltop House (sample)', 'address' => '7 Example Rise, Sampletown',
                'notes' => null,
                'out' => '11:00', 'in' => '16:00', 'same_day' => true, 'estimate' => 180,
                'out_guest' => 'Riley', 'out_guests' => 4, 'in_guest' => 'Casey', 'in_guests' => 2, 'nights' => 2,
                'prep' => [
                    ['kind' => 'cot', 'which' => 'arrival', 'label' => 'Cot', 'text' => 'Cot requested'],
                ],
                'state' => TurnoverState::Scheduled, 'done' => 0,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private static function card(array $t, string $timezone): array
    {
        /** @var CarbonImmutable $day */
        $day = $t['day'];
        $out = CarbonImmutable::parse($day->toDateString().' '.$t['out'], $timezone);
        $in = $t['in'] === null ? null : CarbonImmutable::parse($day->toDateString().' '.$t['in'], $timezone);
        $window = $in === null ? null : (int) floor(($in->getTimestamp() - $out->getTimestamp()) / 60);
        /** @var TurnoverState $state */
        $state = $t['state'];
        $total = count(self::checklist());

        return [
            'id' => $t['id'],
            'reference' => $t['reference'],
            'kind' => 'cleaning',
            'date' => $day->toDateString(),
            'timezone' => $timezone,
            'is_today' => $day->isSameDay(CarbonImmutable::now($timezone)),
            'property' => [
                'id' => $t['id'].'-property',
                'name' => $t['name'],
                'address' => $t['address'],
                'map_url' => null,
            ],
            'unit' => null,
            'access' => [
                'notes' => $t['notes'],
                'codes' => $t['id'] === 'sample-1'
                    ? [['label' => 'Front door (sample)', 'code' => '2468', 'valid_from' => $out->subHour()->toIso8601String(), 'valid_until' => ($in ?? $out->addHours(6))->toIso8601String()]]
                    : [],
            ],
            'checkout' => [
                'at' => $out->toIso8601String(),
                'late' => false,
                'guest_first_name' => $t['out_guest'],
                'guests' => $t['out_guests'],
            ],
            'next_check_in' => $in === null ? null : [
                'at' => $in->toIso8601String(),
                'date' => $day->toDateString(),
                'early' => false,
                'same_day' => $t['same_day'],
                'guest_first_name' => $t['in_guest'],
                'guests' => $t['in_guests'],
                'nights' => $t['nights'],
            ],
            'window' => [
                'from' => $out->toIso8601String(),
                'until' => $in?->toIso8601String(),
                'minutes' => $window,
                'estimated_minutes' => $t['estimate'],
                'tight' => $window !== null && $window < $t['estimate'],
            ],
            'prep_notes' => $t['prep'],
            'state' => $state->value,
            'state_label' => $state->label(),
            'state_colour' => $state->colour(),
            'timer' => $state === TurnoverState::InProgress
                ? ['started_at' => CarbonImmutable::now()->subMinutes(40)->toIso8601String(), 'completed_at' => null, 'elapsed_minutes' => 40, 'estimated_minutes' => $t['estimate']]
                : ['started_at' => null, 'completed_at' => null, 'elapsed_minutes' => null, 'estimated_minutes' => $t['estimate']],
            'checklist' => ['done' => $t['done'], 'total' => $total],
            'counts' => ['media' => 0, 'open_supply_flags' => 0, 'reports' => 0],
            'issue' => null,
            'ready' => null,
            'actions' => [
                'accept' => $state === TurnoverState::Scheduled,
                'start' => in_array($state, [TurnoverState::Scheduled, TurnoverState::Accepted], true),
                'mark_ready' => $state === TurnoverState::InProgress,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private static function details(array $t): array
    {
        $sections = [];

        foreach (self::checklist() as $index => [$section, $label, $proof]) {
            $sections[$section] ??= ['name' => $section, 'items' => []];
            $sections[$section]['items'][] = [
                'id' => sprintf('%s-item-%d', $t['id'], $index + 1),
                'label' => $label,
                'section' => $section,
                'status' => $index < $t['done'] ? 'passed' : 'pending',
                'note' => null,
                'proof' => $proof,
                'proof_met' => $proof === null,
                'media' => [],
            ];
        }

        return [
            'checklist' => ['done' => $t['done'], 'total' => count(self::checklist()), 'sections' => array_values($sections)],
            'media' => [],
            'supply_flags' => [],
            'reports' => [],
            'blockers' => [],
            'limits' => MediaRules::limits(),
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string|null}>
     */
    private static function checklist(): array
    {
        return [
            ['Kitchen', 'Empty and run the dishwasher', null],
            ['Kitchen', 'Wipe counters, hob and sink', null],
            ['Kitchen', 'Photo of the finished kitchen', 'photo'],
            ['Bedroom', 'Strip and make the beds', null],
            ['Bedroom', 'Fresh towels on each bed', null],
            ['Bathroom', 'Clean toilet, shower and mirror', null],
            ['Bathroom', 'Restock toilet paper and soap', null],
            ['Final check', 'Walkthrough video of every room', 'video'],
        ];
    }
}
