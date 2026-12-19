<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Inbound webhooks
|--------------------------------------------------------------------------
|
| Mounted at /webhooks. Each provider verifies its own signature inside the
| controller before anything is trusted; there is no shared authentication
| middleware because every provider signs differently.
|
*/

use App\Http\Controllers\Api\Webhooks\ChannelWebhookController;
use App\Http\Controllers\Api\Webhooks\ShopifyWebhookController;
use App\Http\Controllers\Api\Webhooks\StripeWebhookController;
use App\Http\Controllers\Api\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * A distribution channel telling us something changed.
 *
 * The account is named in the path and the request is verified by that
 * channel's own adapter — each one signs differently, which is why there is no
 * shared middleware here. An unverified request is refused without being
 * recorded, so nobody who finds the URL can fill the table.
 *
 * Throttled by account rather than by caller address: a channel's webhooks all
 * arrive from its own infrastructure, so limiting by address would have one
 * customer's busy day throttle another's.
 */
Route::post('channels/{account}', ChannelWebhookController::class)
    ->middleware('throttle:channel-webhooks')
    ->whereUlid('account')
    ->name('channels');

/*
 * Stripe reporting on booking-website payments. Verified by its signature in
 * the controller; throttled as one sender, generously, because a busy day's
 * events all come from Stripe.
 */
Route::post('stripe', StripeWebhookController::class)
    ->middleware('throttle:stripe-webhooks')
    ->name('stripe');

/*
 * Clients' Shopify stores reporting paid orders, refunds and the platform
 * app's removal, plus Shopify's privacy requests. Verified by Shopify's
 * signature in the controller; throttled as one sender.
 */
Route::post('shopify', ShopifyWebhookController::class)
    ->middleware('throttle:shopify-webhooks')
    ->name('shopify');

/*
 * Meta's WhatsApp Business Platform for one organization's number. The GET
 * is Meta's one-time verification handshake (the verify token); every POST
 * is signed with the app secret and checked before anything is recorded.
 * Throttled by account, like the channels above.
 */
Route::get('whatsapp/{account}', [WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:channel-webhooks')
    ->whereUlid('account')
    ->name('whatsapp.verify');

Route::post('whatsapp/{account}', [WhatsAppWebhookController::class, 'receive'])
    ->middleware('throttle:channel-webhooks')
    ->whereUlid('account')
    ->name('whatsapp.receive');
