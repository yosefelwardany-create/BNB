<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells a signed-in caller how long the database took for an answer and how
 * many reads it made, in a standard `Server-Timing` header that a browser's
 * network panel shows next to the request.
 *
 * That is how slowness is told apart from outside: a long answer with a short
 * database time is the server or the network; a long database time over a
 * handful of reads is a distant database; one over dozens is a screen that
 * reads row by row. Signed-out callers are told nothing.
 */
class AddServerTiming
{
    public function handle($request, Closure $next): Response
    {
        $started = microtime(true);
        $queries = 0;
        $milliseconds = 0.0;

        DB::listen(function (QueryExecuted $query) use (&$queries, &$milliseconds): void {
            $queries++;
            $milliseconds += $query->time;
        });

        /** @var Response $response */
        $response = $next($request);

        if (Auth::hasUser()) {
            $response->headers->set('Server-Timing', sprintf(
                'db;dur=%.1f;desc="%d queries", app;dur=%.1f',
                $milliseconds,
                $queries,
                (microtime(true) - $started) * 1000,
            ));
        }

        return $response;
    }
}
