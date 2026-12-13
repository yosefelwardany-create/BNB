<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Operations\CleanerPortal\CleanerPerspectiveResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "View as cleaner" only ever looks.
 *
 * Any change to the cleaner portal that carries `view_as`, in the address or
 * the body, is refused before anything else runs: a host previewing a
 * cleaner's day cannot accept, start, tick, upload, flag or report on their
 * behalf, and nobody is told anything.
 */
final class RefuseCleanerPreviewWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && ($request->query->has('view_as') || $request->has('view_as'))) {
            return response()->json(['message' => CleanerPerspectiveResolver::PREVIEW_ONLY, 'reason' => 'preview'], 403);
        }

        return $next($request);
    }
}
