<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Properties\Services\LocationTimezone;
use App\Domain\Users\Models\PersonalAccessToken;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\PermissionRegistry;
use App\Support\FrontendUrl;
use App\Support\Storage\ByteRangeFiles;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Tenancy and auditing are request-lifetime singletons: everything in
        // the application resolves the *same* instance so the bound tenant and
        // the correlation id are consistent.
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(AccessControl::class);
        $this->app->scoped(LocationTimezone::class);
    }

    public function boot(): void
    {
        $this->configureModels();
        // Sign-in tokens that do not write "last used" on every request.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        // A queue worker runs many jobs in one process; what one job learned
        // about a member's access is not the next one's to reuse.
        Queue::before(fn () => $this->app->make(AccessControl::class)->flushMemo());
        $this->configureMorphMap();
        $this->configureGate();
        $this->configureUrls();
        $this->configureAuthNotifications();
        $this->configureFactories();
        $this->configureRateLimiters();
        // Signed links to the server's own disk answer byte ranges (video).
        ByteRangeFiles::serveLocalDisks();
    }

    /**
     * Named rate limiters.
     *
     * The guest portal is keyed by the *token*, not by the caller's address.
     * Two different reasons, and both matter: a family sharing one hotel
     * wifi is several callers from one address and must not throttle each
     * other, and somebody guessing tokens is one address trying many tokens,
     * which an address-keyed limiter would barely slow. Keying by the token
     * makes each guess cost a fresh bucket, which is what makes brute-forcing
     * a 32-character token pointless rather than merely slow.
     */
    private function configureRateLimiters(): void
    {
        RateLimiter::for('guest-portal', fn (Request $request) => Limit::perMinute(60)
            ->by('portal:'.$request->route('token')));

        // Booking websites: public pages, by visitor. Generous enough for a
        // guest paging through photos and search results, low enough that a
        // scraper cannot price every night of every listing in a minute.
        RateLimiter::for('sites', fn (Request $request) => Limit::perMinute((int) config('pms.sites.page_requests_per_minute', 120))
            ->by('sites:'.$request->ip()));

        // Photos and a site's own images, counted apart from its pages.
        RateLimiter::for('site-assets', fn (Request $request) => Limit::perMinute((int) config('pms.sites.asset_requests_per_minute', 600))
            ->by('site-assets:'.$request->ip()));

        // Counted per sender, before the signature is read: one shared count
        // would let anybody who posts to the address hold Stripe's own
        // deliveries back.
        RateLimiter::for('shopify-webhooks', fn (Request $request) => Limit::perMinute(1200)
            ->by('shopify-webhooks:'.$request->ip()));

        RateLimiter::for('stripe-webhooks', fn (Request $request) => Limit::perMinute((int) config('pms.sites.stripe_webhook_requests_per_minute', 1200))
            ->by('stripe-webhooks:'.$request->ip()));

        RateLimiter::for('site-checkouts', fn (Request $request) => Limit::perMinute((int) config('pms.sites.checkout_requests_per_minute', 10))
            ->by('site-checkouts:'.$request->ip()));

        // Tighter, because these move money or send messages.
        RateLimiter::for('guest-portal-write', fn (Request $request) => Limit::perMinute(10)
            ->by('portal-write:'.$request->route('token')));

        /*
         * A bot answering a question it was asked earlier, keyed by its token
         * for the same reason as above.
         *
         * Low on purpose: the token works once, so a bot has no legitimate
         * reason to use it twice, and anything hammering one is either broken or
         * guessing. Not one per minute, because a retry after a dropped
         * connection is a legitimate second attempt and refusing it would lose
         * an answer somebody's bot spent two minutes producing.
         */
        /*
         * A channel pushing events at us.
         *
         * Keyed by the account in the path, not the caller's address: a
         * channel's webhooks all arrive from its own infrastructure, so an
         * address-keyed limit would let one customer's busy morning throttle
         * everybody else's bookings. Generous, because a channel catching up
         * after an outage legitimately sends a burst, and a dropped booking
         * costs more than the work of accepting one.
         */
        RateLimiter::for('channel-webhooks', fn (Request $request) => Limit::perMinute(600)
            ->by('channel-webhook:'.$request->route('account')));

        RateLimiter::for('agent-callback', fn (Request $request) => Limit::perMinute(6)
            ->by('agent-callback:'.$request->route('token')));
    }

    /**
     * Models live under app/Domain/<Domain>/Models, which Laravel's default
     * guesser would map to a nested factory namespace. Factories are kept flat
     * in database/factories, so the class basename is what resolves them.
     */
    private function configureFactories(): void
    {
        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => 'Database\\Factories\\'.class_basename($modelName).'Factory',
        );
    }

    /**
     * Point the built-in auth emails at the right places.
     *
     * Verification links must resolve against the prefixed API route name, and
     * password reset links belong on the front end, not the API host.
     */
    private function configureAuthNotifications(): void
    {
        VerifyEmail::createUrlUsing(function (object $notifiable): string {
            return URL::temporarySignedRoute(
                'api.v1.verification.verify',
                now()->addMinutes((int) config('auth.verification.expire', 60)),
                [
                    'id' => $notifiable->getKey(),
                    'hash' => sha1($notifiable->getEmailForVerification()),
                ],
            );
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            return FrontendUrl::to(sprintf(
                'reset-password?token=%s&email=%s',
                $token,
                urlencode($notifiable->getEmailForPasswordReset()),
            ));
        });
    }

    private function configureModels(): void
    {
        // Fail loudly in development when a relationship was not eager loaded
        // or a non-existent attribute is read. Both are silent performance and
        // correctness bugs in production otherwise.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Model::unguard(false);
    }

    /**
     * Stable morph aliases.
     *
     * Polymorphic columns store these short names instead of fully-qualified
     * class names, so classes can be moved between namespaces without a data
     * migration — which matters because domains here are designed to be
     * extractable into services later.
     */
    private function configureMorphMap(): void
    {
        Relation::enforceMorphMap(config('morph-map'));
    }

    private function configureGate(): void
    {
        // Permission names from the registry resolve straight through the
        // access-control service. Anything else (model policies) falls through
        // to the normal Gate resolution by returning null.
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! $user instanceof User) {
                return null;
            }

            if ($user->isPlatformAdmin()) {
                return true;
            }

            if (! PermissionRegistry::exists($ability)) {
                return null;
            }

            return app(AccessControl::class)->allows($user, $ability);
        });
    }

    private function configureUrls(): void
    {
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
