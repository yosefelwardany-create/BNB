<?php

declare(strict_types=1);

return [
    'operating_currency' => env('PMS_OPERATING_CURRENCY', 'CAD'),

    /*
    |--------------------------------------------------------------------------
    | Habitat Home
    |--------------------------------------------------------------------------
    |
    | `on` makes Home the homepage, with the Dashboard one click away.
    | `available` keeps the Dashboard as the homepage and puts Home in the
    | menu. `off` hides Home everywhere and refuses its API; nothing said or
    | decided there is deleted, and it is back as it was when switched on.
    |
    */
    'home' => [
        'mode' => env('HABITAT_HOME', 'on'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reservation defaults
    |--------------------------------------------------------------------------
    |
    | Organizations override these per property; the values here are only the
    | fallback used when nothing more specific is configured.
    |
    */
    'reservations' => [
        'default_check_in_time' => '15:00',
        'default_check_out_time' => '11:00',
        'confirmation_code_prefix' => 'HB',

        // How long a "tentative" hold survives before the availability it
        // occupies is released back to the calendar.
        'hold_minutes' => 30,

        // Maximum nights in a single stay. Guards against fat-fingered date
        // entry producing a five-year booking.
        'max_nights' => 365,
    ],

    /*
    |--------------------------------------------------------------------------
    | Availability
    |--------------------------------------------------------------------------
    */
    'availability' => [
        // How far ahead the calendar and channel synchronisation publish.
        'horizon_days' => 730,

        // Turnaround time reserved between a checkout and the next check-in
        // when the property has no explicit preparation buffer.
        'default_preparation_hours' => 0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pricing
    |--------------------------------------------------------------------------
    */
    'pricing' => [
        // Quotes older than this are recalculated rather than honoured, so a
        // stale price can never be booked.
        'quote_ttl_minutes' => 30,

        'max_rule_depth' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Each integration category resolves an implementation through its own
    | interface. "mock" implementations are real, working local implementations
    | used for development and tests — they are never presented to the user as
    | a live connection to a third party.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | What a newly registered company gets
    |--------------------------------------------------------------------------
    |
    | No plan means no caps and every feature, because a null plan resolves to
    | unlimited throughout — see Organization::allows() and effectiveLimits().
    | That is the current policy: sign up and the whole product is yours.
    |
    | `status` and `trial_days` only decide what the interface *says*. A trial
    | that expires is displayed and never enforced, so leaving a 30-day clock
    | running on an account with unlimited access was telling people their access
    | was about to end when it was not.
    |
    | When there is something to sell, set `status` to `trial`, give
    | `trial_days` a number, and assign a plan on registration. This block is the
    | only thing that has to change.
    |
    */
    'registration' => [
        /*
         * Whether a stranger can create a company by filling in a form.
         *
         * Off. This platform manages properties and bills a commission on what
         * they earn; it does not sell seats. Every account is created by the
         * management company — staff by invitation, owners from the property
         * they own — so an open sign-up form creates nothing useful and leaves
         * empty organizations behind that nobody can see or clean up.
         *
         * Kept as a switch rather than deleting the endpoint, because the code
         * that provisions an organization is still how the first one was made
         * and how tests make theirs.
         */
        'open' => (bool) env('REGISTRATION_OPEN', false),

        'status' => env('REGISTRATION_STATUS', 'active'),
        'trial_days' => env('REGISTRATION_TRIAL_DAYS') === null
            ? null
            : (int) env('REGISTRATION_TRIAL_DAYS'),
    ],

    /*
     * The per-property bots, where an operator runs one for each flat.
     *
     * `allow_insecure` exists for local development and nothing else. With it on,
     * a bot endpoint may be plain http and may resolve to a private address —
     * which in production would hand every tenant a way to make this server read
     * its own metadata service back to them. It defaults off and no request can
     * turn it on.
     */
    'agents' => [
        'bot' => [
            'timeout' => (int) env('AGENT_BOT_TIMEOUT', 20),
            'allow_insecure' => (bool) env('AGENT_BOT_ALLOW_INSECURE', false),
        ],

        /*
         * Asking a bot that answers later.
         *
         * `timeout` is how long Habitat waits for the webhook to *accept* the
         * question, not to answer it — accepting should take a moment, and
         * anything that does not is more likely to be down than thinking.
         *
         * `window_minutes` is how long the callback token stays good. Long
         * enough for a real agent run, short enough that a key to a write is not
         * left lying about because somebody turned their bot off.
         */
        'webhook' => [
            'timeout' => (int) env('AGENT_WEBHOOK_TIMEOUT', 10),
            'window_minutes' => (int) env('AGENT_WEBHOOK_WINDOW_MINUTES', 30),
        ],

        /*
         * The documents an agent answers from.
         *
         * `refresh_minutes` is how far behind a copy is allowed to fall. An hour
         * is the right trade for a house manual: short enough that a correction
         * reaches guests the same morning, long enough not to re-fetch every
         * document every few minutes to learn that nothing changed.
         */
        'knowledge' => [
            'timeout' => (int) env('AGENT_KNOWLEDGE_TIMEOUT', 20),
            'refresh_minutes' => (int) env('AGENT_KNOWLEDGE_REFRESH_MINUTES', 60),
        ],

        /*
         * Things the agent proposes to do and a person approves.
         *
         * `window_hours` is how long a proposal stays approvable. A proposal is
         * about a situation, and the situation moves: approving a two-week-old
         * "block this weekend" blocks a weekend somebody has since sold. Two
         * days is long enough to cover a weekend away from the inbox and short
         * enough that nothing stale is one click from executing.
         */
        'actions' => [
            'window_hours' => (int) env('AGENT_ACTION_WINDOW_HOURS', 48),
        ],

        /*
         * Learning from finished threads, with a person approving each change.
         *
         * Off for every property until somebody with `agents.manage` switches
         * it on; nothing here turns it on. `days` (ISO weekdays, 1 is Monday)
         * and `hour` are the default slot in each property's own clock, and a
         * property can choose its own. A thread counts as finished when it is
         * closed or archived, or nobody has written for `quiet_days`.
         * `proposal_days` is how long a proposal waits before it expires.
         */
        'learning' => [
            'days' => [1, 4],
            'hour' => (int) env('AGENT_LEARNING_HOUR', 6),
            'quiet_days' => (int) env('AGENT_LEARNING_QUIET_DAYS', 7),
            'first_lookback_days' => (int) env('AGENT_LEARNING_FIRST_LOOKBACK_DAYS', 14),
            'max_threads' => (int) env('AGENT_LEARNING_MAX_THREADS', 40),
            'max_proposals' => (int) env('AGENT_LEARNING_MAX_PROPOSALS', 10),
            'proposal_days' => (int) env('AGENT_LEARNING_PROPOSAL_DAYS', 14),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound side effects
    |--------------------------------------------------------------------------
    |
    | One switch for every call that changes something outside this system:
    | Hostex writes, outbound webhook deliveries and HTTP property bots. Off in
    | test and staging environments so that a real credential entered by
    | mistake cannot reach a live account. Reads (Hostex pulls, the documented
    | calendar query) are unaffected.
    |
    */
    'outbound' => [
        'enabled' => (bool) env('OUTBOUND_INTEGRATIONS_ENABLED', true),
    ],

    'providers' => [
        'payments' => env('PAYMENTS_DEFAULT_PROVIDER', 'mock'),
        'ai' => env('AI_DEFAULT_PROVIDER', 'echo'),
        'locks' => env('LOCKS_DEFAULT_PROVIDER', 'mock'),
        'exchange_rates' => env('EXCHANGE_RATE_PROVIDER', 'stored'),
        'identity' => env('IDENTITY_VERIFIER', 'local'),

        // How a message leaves when its conversation has no channel thread to
        // reply into. The email transport reports itself as not live whenever
        // the mailer cannot actually deliver, so this default never overstates
        // what happened to a guest's message.
        'messaging' => env('MESSAGING_DEFAULT_TRANSPORT', 'email'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Smart locks
    |--------------------------------------------------------------------------
    |
    | How far either side of the stay a guest's code works. Padded at both ends
    | on purpose: a guest whose taxi arrived early should not be standing
    | outside until three o'clock exactly, and a departing guest needs the door
    | to still open while they carry their bags down.
    |
    */
    'locks' => [
        'early_access_minutes' => env('LOCKS_EARLY_ACCESS_MINUTES', 60),
        'late_access_minutes' => env('LOCKS_LATE_ACCESS_MINUTES', 60),

        // How far ahead codes are programmed. Too early wastes a lock's finite
        // code slots; too late risks the lock being offline when it matters.
        'issue_days_ahead' => env('LOCKS_ISSUE_DAYS_AHEAD', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Channels
    |--------------------------------------------------------------------------
    */
    'channels' => [
        'sync_enabled' => env('CHANNELS_SYNC_ENABLED', true),
        'max_attempts' => env('CHANNELS_MAX_ATTEMPTS', 6),

        /*
         * ARI budget, per property, per minute.
         *
         * Channex documents 20 ARI per minute per property, and — this is the
         * part that matters — it is two separate ceilings, not one shared
         * pool: 10 availability requests and 10 restriction-and-price
         * requests. A single bucket of 20 would happily send 20 availability
         * calls and breach the real limit, so they are counted apart.
         *
         * Per *property*, not per connection. One connection can carry
         * hundreds of properties and each gets its own allowance at the far
         * end; budgeting per connection would throttle a large account to a
         * fraction of what it is entitled to send.
         *
         * Spending a budget defers the rest of that property's queue to the
         * next run rather than dropping it, so lowering these slows the
         * calendar down but never loses a change.
         *
         * https://docs.channex.io/api-v.1-documentation/rate-limits
         */
        /*
         * How many days a full sync restates.
         *
         * 500 is what Channex specifies for the full sync its certification
         * requires. Deliberately not the 730-day publishing horizon: a full
         * sync is a defined operation with a defined size, and the message has
         * to fit in one call.
         */
        'full_sync_days' => (int) env('CHANNELS_FULL_SYNC_DAYS', 500),

        /*
         * How long after a change its push leaves, in seconds.
         *
         * Long enough that changes made together — a price and a minimum stay
         * saved in one go, a season edited night by night — leave as one
         * message per property; short enough that somebody watching the
         * channel sees it arrive. The five-minute scheduler stays underneath.
         * Null switches it off and leaves pushes to the scheduler.
         */
        'push_delay_seconds' => env('CHANNELS_PUSH_DELAY_SECONDS', 10),

        'availability_pushes_per_minute' => (int) env('CHANNELS_AVAILABILITY_PER_MINUTE', 10),

        'rate_pushes_per_minute' => (int) env('CHANNELS_RATE_PER_MINUTE', 10),

        // Base delay in seconds; retries back off exponentially from here.
        'retry_base_delay' => 30,

        /*
         * Hostex, which is a channel manager rather than an OTA.
         *
         * It already holds the partner agreements the OTAs above require, which
         * is what makes it the first channel here that can genuinely send a
         * guest message rather than simulate one. The access token is per
         * organization and lives on the channel account; these are the settings
         * that are the same for everybody.
         */
        'hostex' => [
            'base_url' => env('HOSTEX_BASE_URL', 'https://api.hostex.io/v3'),
            'timeout' => (int) env('HOSTEX_TIMEOUT', 20),
        ],

        /*
         * Channex, the channel manager the platform is certified against.
         *
         * The base URL defaults to **production**, app.channex.io, which
         * Channex confirmed at the end of certification. A connection made for
         * staging says so itself (its `base_url` credential, chosen when it is
         * connected), so one deployment serves both; CHANNEX_BASE_URL only
         * changes what a connection that does not say talks to.
         *
         * The API key is per connection and lives encrypted on the channel
         * account, not here; a deployment-wide key would make one tenant's
         * credential able to move another tenant's rates.
         *
         * Thirty seconds rather than twenty: a full sync is a single message
         * of up to 10mb, and Channex queues it before answering.
         */
        'channex' => [
            'base_url' => env('CHANNEX_BASE_URL', 'https://app.channex.io/api/v1'),
            'timeout' => (int) env('CHANNEX_TIMEOUT', 30),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound webhooks
    |--------------------------------------------------------------------------
    */
    'webhooks' => [
        'max_attempts' => env('WEBHOOKS_MAX_ATTEMPTS', 8),
        'timeout' => env('WEBHOOKS_TIMEOUT', 10),
        'retry_base_delay' => 15,
        'signature_header' => 'X-Habitat-Signature',
        'timestamp_header' => 'X-Habitat-Timestamp',
        'tolerance_seconds' => 300,

        // Whether an endpoint may point at a private or loopback address.
        // False everywhere that matters: a webhook URL is user-supplied and
        // fetched by our server, so without this it is a server-side request
        // forgery against the cloud metadata service and anything else bound
        // to the private network. True only for local development, where the
        // receiver under test is on localhost.
        'allow_local_endpoints' => env('WEBHOOKS_ALLOW_LOCAL_ENDPOINTS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Guest portal
    |--------------------------------------------------------------------------
    */
    'guest_portal' => [
        // Guests access their reservation with an unguessable token rather than
        // an account. The token is valid from booking until after checkout.
        'token_bytes' => 32,
        'valid_days_after_checkout' => 14,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queues
    |--------------------------------------------------------------------------
    |
    | Named queues so that a burst of channel synchronisation cannot delay a
    | guest's booking confirmation email.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Booking websites
    |--------------------------------------------------------------------------
    |
    | Requests a minute per visitor. Pages are priced live, so they are held
    | lower; a page asks for a dozen photos at once, so images are counted on
    | their own and never spend a guest's page allowance.
    |
    */
    'sites' => [
        'page_requests_per_minute' => (int) env('SITES_PAGE_REQUESTS_PER_MINUTE', 120),
        'asset_requests_per_minute' => (int) env('SITES_ASSET_REQUESTS_PER_MINUTE', 600),
        // Asking a site to hold a stay; each hold closes real nights.
        'checkout_requests_per_minute' => (int) env('SITES_CHECKOUT_REQUESTS_PER_MINUTE', 10),
        // Stripe's webhook deliveries, per sending address.
        'stripe_webhook_requests_per_minute' => (int) env('STRIPE_WEBHOOK_REQUESTS_PER_MINUTE', 1200),
    ],

    'queues' => [
        'default' => 'default',
        'messaging' => 'messaging',
        'channels' => 'channels',
        'webhooks' => 'webhooks',
        'automation' => 'automation',
        'reports' => 'reports',
        'imports' => 'imports',
        'ai' => 'ai',
    ],

    /*
    |--------------------------------------------------------------------------
    | The admin application
    |--------------------------------------------------------------------------
    |
    | Where the built SPA's entry point lives. The Vite build writes here, and
    | the web server serves it directly; the path is configurable so a
    | deployment that puts the bundle elsewhere does not have to patch code.
    |
    */
    'admin' => [
        'index_path' => env('ADMIN_INDEX_PATH', public_path('app/index.html')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Money
    |--------------------------------------------------------------------------
    */
    'currencies' => [
        'AED', 'AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EGP', 'EUR',
        'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'JPY', 'KRW', 'MAD', 'MXN',
        'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'QAR', 'RON', 'SAR', 'SEK', 'SGD',
        'THB', 'TRY', 'USD', 'VND', 'ZAR',
    ],
];
