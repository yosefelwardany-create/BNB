<?php

use App\Domain\Integrations\Exceptions\AIProviderUnavailableException;
use App\Http\Middleware\AddServerTiming;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureClientReadOnly;
use App\Http\Middleware\EnsureOwnWebsite;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlatformAdministrator;
use App\Http\Middleware\FailClosedTenancy;
use App\Http\Middleware\ResolveOrganization;
use App\Support\Concerns\CrossTenantWriteException;
use App\Support\Tenancy\TenantNotResolvedException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // The admin SPA, the staff app and future mobile clients all talk
            // to the same versioned REST API.
            Route::middleware('api')
                ->prefix('api/v1')
                ->name('api.v1.')
                ->group(base_path('routes/api.php'));

            // Tokenised, unauthenticated surfaces: the guest portal, the
            // public booking engine and inbound provider webhooks.
            Route::middleware('api')
                ->prefix('api/public')
                ->name('api.public.')
                ->group(base_path('routes/public.php'));

            // Booking websites: public HTML pages. No session and no cookie,
            // and tenancy fails closed exactly as on the API.
            Route::middleware([
                AssignRequestId::class,
                FailClosedTenancy::class,
                SubstituteBindings::class,
            ])
                ->prefix('sites')
                ->name('sites.')
                ->group(base_path('routes/sites.php'));

            Route::middleware('api')
                ->prefix('webhooks')
                ->name('webhooks.')
                ->group(base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            // First, so its timing covers everything after it.
            AddServerTiming::class,
            AssignRequestId::class,
            // A tenant-scoped read with no account context is refused for the
            // whole request, whichever route it reaches.
            FailClosedTenancy::class,
            EnsureFrontendRequestsAreStateful::class,
        ]);

        // Appended to every API request: a client login must not be able to
        // write through any route, so the check lives here rather than on each
        // of the routes that would have to remember it.
        $middleware->api(append: [
            EnsureClientReadOnly::class,
        ]);

        $middleware->web(prepend: [
            AssignRequestId::class,
        ]);

        // A signed-out call to the API is answered 401, whatever it accepts.
        // Without this, one that did not ask for JSON was sent to a "login"
        // route this app does not have, and got a 500 instead. People sign in
        // at the app's own page.
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : '/app/login');

        /*
         * The visitor's own address, not the router's.
         *
         * Render's router and Caddy sit on private addresses in front of the
         * app, and the visitor arrives in X-Forwarded-For. Trusted only from
         * private ranges — the same rule Caddy already applies — so nobody on
         * the internet can claim to be somebody else. Without it every guest
         * shares one rate-limit bucket, and one busy site refuses them all.
         */
        $middleware->trustProxies(at: [
            '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', 'fc00::/7', '::1',
        ]);

        $middleware->alias([
            'organization' => ResolveOrganization::class,
            // Machine callers. Binds its own tenant from the key, so unlike a
            // user session it can never be pointed at another organization by
            // a header.
            'api-key' => AuthenticateApiKey::class,
            'permission' => EnsurePermission::class,
            // The platform owner's own gate: the is_platform_admin flag, not a
            // permission, because every permission is grantable by a client's
            // administrator and none of them may lead here.
            'platform-admin' => EnsurePlatformAdministrator::class,
            // A client's own site, in the client portal: any other answers 404.
            'own-website' => EnsureOwnWebsite::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        // Tenancy always resolves immediately after authentication.
        $middleware->priority([
            AssignRequestId::class,
            FailClosedTenancy::class,
            EncryptCookies::class,
            StartSession::class,
            Authenticate::class,
            AuthenticateApiKey::class,
            ResolveOrganization::class,
            EnsureClientReadOnly::class,
            EnsurePlatformAdministrator::class,
            SubstituteBindings::class,
            EnsurePermission::class,
            Authorize::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        (require __DIR__.'/../routes/schedule.php')($schedule);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->is('webhooks/*')
                || $request->is('sites/*/api/*')
                || $request->expectsJson(),
        );

        $exceptions->render(function (TenantNotResolvedException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'No organization is bound to this request.',
                ], 403);
            }

            return null;
        });

        /*
         * An AI capability was asked for and no provider can answer: the
         * deployment has assisted drafting switched off, or a key is missing, or
         * the model could not be reached. 422 with the provider's own sentence,
         * because every one of those is a configuration fact somebody can act on
         * — and because the alternative a caller would otherwise reach for is
         * substituting a canned reply, which would put words in a guest's inbox
         * that no model wrote.
         */
        $exceptions->render(function (AIProviderUnavailableException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return null;
        });

        $exceptions->render(function (CrossTenantWriteException $e, Request $request) {
            report($e);

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }

            return null;
        });
    })->create();
