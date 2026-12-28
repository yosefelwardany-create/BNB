<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Anthropic
    |--------------------------------------------------------------------------
    |
    | The key is what makes the Claude provider live. Without it the provider
    | reports itself as a simulation and every surface that shows a drafted
    | reply says so, rather than the feature quietly doing nothing.
    |
    */

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),

        /*
         * Only needed for an organization-level key.
         *
         * A key created inside a workspace already carries its scope and this
         * stays empty. A key created at the organization level does not, and the
         * API refuses the request outright rather than guessing which workspace
         * to bill — correctly, since the guess would be somebody's invoice. Set
         * this to that workspace's id and the header travels with every call.
         */
        'workspace' => env('ANTHROPIC_WORKSPACE_ID'),

        /*
         * Haiku is the default because the guest agent's work is short: a
         * classification and a three-sentence reply from a fixed set of facts.
         * Set ANTHROPIC_MODEL to a larger model where the wording matters more
         * than the bill, and re-run `php artisan agent:evaluate` — that is what
         * the eval suite is for, and the two numbers it prints are the only
         * honest basis for the trade.
         */
        'model' => env('ANTHROPIC_MODEL', 'claude-haiku-4-5'),

        /*
         * The model that compares a photo of an apartment with its standard.
         * A clean closes on its answer, and it has to see a crumb or a
         * hairline crack, so it is a larger one than the guest agent's.
         *
         * Opus 5.6 needs an Anthropic organization with 30-day data
         * retention; under zero data retention set claude-opus-5-5.
         */
        'inspection_model' => env('ANTHROPIC_INSPECTION_MODEL', 'claude-opus-5-6'),

        /*
         * US dollars per million tokens, as published in April 2026.
         *
         * A local copy, which means it can go stale. It is here rather than
         * hard-coded so `php artisan ai:check` can report what a call actually
         * cost — and a model that is not in this list is reported as "no price
         * on file" rather than priced with a guess, because a confidently wrong
         * figure on a cost report is worse than an absent one.
         *
         * `cache_write` is the surcharge for putting a prefix in the cache and
         * `cache_read` the discount for reading it back. Both are per million
         * tokens like the others.
         */
        'prices' => [
            'claude-haiku-4-5' => ['input' => 1.00, 'output' => 5.00, 'cache_write' => 1.25, 'cache_read' => 0.10],
            'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.20],
            'claude-opus-5-6' => ['input' => 4.00, 'output' => 20.00, 'cache_write' => 5.00, 'cache_read' => 0.20],
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
        ],

        /*
         * The smallest prompt each model will cache, in tokens. Below it the
         * cache breakpoint is a silent no-op: `cache_write` comes back zero and
         * nothing is saved. Worth recording because the numbers are not
         * intuitive — Haiku's minimum is eight times Opus 5's — and because the
         * agent's facts block sits near the line for a sparsely filled property.
         */
        'cache_minimums' => [
            'claude-haiku-4-5' => 4096,
            'claude-sonnet-5' => 1024,
            'claude-opus-5' => 512,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Clients' Shopify stores, each through its own Shopify app whose keys
    // are kept on the store's connection (docs/shopify-app-setup.md).
    'shopify' => [
        'api_version' => env('SHOPIFY_API_VERSION', '2026-10'),
        // Make and delete one-off orders for stays; read their payment and refunds.
        'scopes' => 'write_draft_orders,read_orders',
    ],

    // The platform owner's Stripe account, which takes payment for every
    // booking website. Booking online is offered only while both keys are set.
    'stripe' => [
        'key' => env('STRIPE_PUBLISHABLE_KEY'),
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Only ever changed to point at a local stand-in such as stripe-mock.
        'api_base' => env('STRIPE_API_BASE', 'https://api.stripe.com'),
    ],

    // Meta's WhatsApp Business Platform (Cloud API), for the WhatsApp Inbox.
    // Where it is and which version, nothing more: each organization's token,
    // app secret and verify token are kept encrypted on its own connection.
    'whatsapp' => [
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),
        'timeout' => (int) env('WHATSAPP_TIMEOUT', 20),
    ],

];
