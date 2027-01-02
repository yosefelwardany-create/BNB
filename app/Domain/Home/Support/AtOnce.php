<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Several small questions to the database in one trip. It is not in the same
 * building as the app, so a trip costs more than most of these queries do.
 */
final class AtOnce
{
    /**
     * Which of these find anything.
     *
     * @param  array<string, Builder>  $queries
     * @return list<string>
     */
    public static function present(array $queries): array
    {
        return array_keys(array_filter((array) self::ask($queries, 'exists(%s)')));
    }

    /**
     * How many each of these finds at each property. Each query selects only
     * the property's id.
     *
     * @param  array<string, Builder>  $queries
     * @return array<string, array<string, int>> property => [key => count]
     */
    public static function byProperty(array $queries): array
    {
        $all = null;

        foreach ($queries as $key => $query) {
            $base = $query->toBase();
            $one = DB::query()->fromRaw('('.$base->toSql().') as rows_found', $base->getBindings())
                ->selectRaw('? as found_by, property_id, count(*) as found', [$key])
                ->groupBy('property_id');
            $all = $all === null ? $one : $all->unionAll($one);
        }

        $found = [];

        foreach ($all?->get() ?? [] as $row) {
            $found[(string) $row->property_id][$row->found_by] = (int) $row->found;
        }

        return $found;
    }

    /** @param  array<string, Builder>  $queries */
    private static function ask(array $queries, string $as): ?object
    {
        if ($queries === []) {
            return null;
        }

        $all = DB::query();

        foreach ($queries as $key => $query) {
            $base = $query->toBase();
            $all->selectRaw(sprintf($as, $base->toSql()).' as '.DB::getQueryGrammar()->wrap($key), $base->getBindings());
        }

        return $all->first();
    }
}
