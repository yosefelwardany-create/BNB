<?php

declare(strict_types=1);

namespace App\Domain\Operations\Support;

use App\Domain\Operations\Enums\TaskStatus;
use App\Domain\Operations\Enums\TurnoverState;
use Illuminate\Database\Eloquent\Builder;

/**
 * {@see TurnoverState::of()} written as SQL, so a schedule can filter and
 * count by state without loading every clean.
 *
 * Each predicate starts from the state's {@see TurnoverState::statuses()} and
 * adds the two flag columns in the same order of precedence the enum uses:
 * cancelled, then needs re-clean, then an issue on open work (a blocked clean
 * counts as one), then the status itself. A test checks every combination
 * against the enum, so the two cannot drift apart unnoticed.
 *
 * Columns are qualified with the table name: the schedule's queries carry
 * subqueries on other tables with columns of the same names.
 */
final class TurnoverStateFilter
{
    private const T = 'tasks';

    /**
     * Narrow a task query to the cleans in any of these states.
     *
     * @param  list<TurnoverState>  $states
     */
    public static function apply(Builder $query, array $states): Builder
    {
        if ($states === []) {
            return $query;
        }

        return $query->where(function (Builder $any) use ($states): void {
            foreach ($states as $state) {
                [$sql, $bindings] = self::predicate($state);
                $any->orWhereRaw('('.$sql.')', $bindings);
            }
        });
    }

    /**
     * The SQL condition for one state, and its bindings.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function predicate(TurnoverState $state): array
    {
        $t = self::T;
        $cancelled = TaskStatus::Cancelled->value;
        $settled = "{$t}.needs_reclean_at is null and {$t}.issue_flagged_at is null and {$t}.status <> ?";
        $someone = "({$t}.assigned_to_id is not null or {$t}.team_id is not null or {$t}.vendor_id is not null)";

        return match ($state) {
            TurnoverState::Cancelled => ["{$t}.status = ?", [$cancelled]],

            TurnoverState::NeedsReclean => ["{$t}.status <> ? and {$t}.needs_reclean_at is not null", [$cancelled]],

            TurnoverState::IssueFlagged => self::in(
                $state,
                "{$t}.needs_reclean_at is null and ({$t}.issue_flagged_at is not null or {$t}.status = ?)",
                [TaskStatus::Blocked->value],
            ),

            TurnoverState::Unassigned => [
                "{$settled} and {$t}.status = ? and not {$someone}",
                [TaskStatus::Blocked->value, TaskStatus::Pending->value],
            ],

            TurnoverState::Scheduled => [
                "{$settled} and ({$t}.status = ? or ({$t}.status = ? and {$someone}))",
                [TaskStatus::Blocked->value, TaskStatus::Assigned->value, TaskStatus::Pending->value],
            ],

            TurnoverState::Accepted, TurnoverState::InProgress => self::in($state, $settled, [TaskStatus::Blocked->value]),

            TurnoverState::Ready => self::in($state, "{$t}.needs_reclean_at is null", []),
        };
    }

    /**
     * Open work with nobody on it, whatever else is true of it: the
     * "Unassigned" quick filter.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function unassigned(): array
    {
        $t = self::T;

        return [
            "{$t}.status not in (?, ?) and {$t}.assigned_to_id is null and {$t}.team_id is null and {$t}.vendor_id is null",
            [TaskStatus::Completed->value, TaskStatus::Cancelled->value],
        ];
    }

    /**
     * Something wrong: an issue flagged on open work, or a finished clean
     * sent back. The "Issues" quick filter.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function issues(): array
    {
        [$flagged, $flaggedBindings] = self::predicate(TurnoverState::IssueFlagged);
        [$reclean, $recleanBindings] = self::predicate(TurnoverState::NeedsReclean);

        return ["({$flagged}) or ({$reclean})", [...$flaggedBindings, ...$recleanBindings]];
    }

    /**
     * The departing booking has another guest arriving in the same space on
     * the same day: the same rule the turnover scheduler and the cards use.
     *
     * @param  list<string>  $blocking  Reservation statuses that hold the dates.
     * @return array{0: string, 1: list<string>}
     */
    public static function sameDay(array $blocking): array
    {
        $t = self::T;
        $marks = implode(', ', array_fill(0, count($blocking), '?'));

        return [
            "exists (select 1 from reservations d join reservations n
                on n.organization_id = d.organization_id
               and n.property_id = d.property_id
               and (d.unit_id is null or n.unit_id = d.unit_id)
               and n.id <> d.id
               and n.check_in_date = d.check_out_date
               and n.status in ({$marks})
             where d.id = {$t}.reservation_id)",
            $blocking,
        ];
    }

    /**
     * @param  list<string>  $bindings
     * @return array{0: string, 1: list<string>}
     */
    private static function in(TurnoverState $state, string $condition, array $bindings): array
    {
        $statuses = $state->statuses();
        $marks = implode(', ', array_fill(0, count($statuses), '?'));

        return [self::T.".status in ({$marks}) and {$condition}", [...$statuses, ...$bindings]];
    }
}
