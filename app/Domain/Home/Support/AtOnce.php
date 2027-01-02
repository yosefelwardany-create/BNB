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
     * How many each of these finds.
     *
     * @param  array<string, Builder>  $queries
     * @return array<string, int>
     */
    public static function counts(array $queries): array
    {
        return array_map(intval(...), (array) self::ask($queries, '(select count(*) from (%s) as rows_found)'));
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
