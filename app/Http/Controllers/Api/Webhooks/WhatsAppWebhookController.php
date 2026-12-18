<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Webhooks;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelWebhookEvent;
use App\Domain\WhatsApp\Jobs\ProcessWhatsAppWebhookEvent;
use App\Domain\WhatsApp\Support\WhatsApp;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Where Meta tells us about a connected WhatsApp number.
 *
 * GET is Meta's verification handshake: it sends the verify token the
 * person typed into the app's webhook settings and a challenge, and gets the
 * challenge back only when the token is the one saved here.
 *
 * POST is an event. Its X-Hub-Signature-256 (an HMAC-SHA256 of the raw body
 * with the app secret) is checked before anything else, and an event that
 * fails it is refused without being recorded, so nobody who finds the URL
 * can fill the table. A signed event is recorded as it arrived and handled
 * on the queue; Meta gets its 200 at once.
 *
 * Nothing here logs or returns a token or a secret.
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly TenantContext $tenancy) {}

    public function verify(Request $request, string $account): Response
    {
        $connection = $this->connection($account);
        $query = $this->hubParameters($request);
        $saved = $connection?->credential('verify_token');

        if ($connection === null || $query['mode'] !== 'subscribe' || ! is_string($saved) || $saved === ''
            || ! hash_equals($saved, $query['verify_token']) || $query['challenge'] === '') {
            return $this->plain('Forbidden', 403);
        }

        $this->tenancy->withoutScope(fn () => $connection->forceFill([
            'metadata' => array_replace($connection->metadata ?? [], ['webhook_verified_at' => CarbonImmutable::now()->toIso8601String()]),
        ])->saveQuietly());

        return $this->plain($query['challenge'], 200);
    }

    public function receive(Request $request, string $account): JsonResponse
    {
        $connection = $this->connection($account);
        $secret = $connection?->credential('app_secret');
        $raw = $request->getContent();

        // The same answer for an unknown account as for a bad signature:
        // telling a caller which account ids exist is telling them what to
        // guess at.
        if ($connection === null || $connection->status === ChannelAccount::STATUS_DISCONNECTED
            || ! is_string($secret) || $secret === '' || ! $this->signed($raw, (string) $request->header('X-Hub-Signature-256', ''), $secret)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json(['status' => 'ignored'], 200);
        }

        $event = $this->tenancy->withoutScope(function () use ($connection, $payload, $raw): ?ChannelWebhookEvent {
            try {
                return DB::transaction(fn (): ChannelWebhookEvent => ChannelWebhookEvent::create([
                    'organization_id' => $connection->organization_id,
                    'channel_account_id' => $connection->getKey(),
                    'type' => $this->type($payload),
                    // Meta gives a delivery no id of its own: the same body
                    // delivered twice is the same event.
                    'provider_event_id' => 'sha256:'.hash('sha256', $raw),
                    'payload' => $payload,
                    'received_at' => CarbonImmutable::now(),
                ]));
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        });

        if ($event === null) {
            return response()->json(['status' => 'duplicate'], 200);
        }

        // When Meta last reached us, for the connection screen. Bookkeeping,
        // not anybody's decision, so it is not audited.
        $this->tenancy->withoutScope(fn () => $connection->forceFill(['last_synced_at' => CarbonImmutable::now()])->saveQuietly());

        ProcessWhatsAppWebhookEvent::dispatch($event->getKey());

        return response()->json(['status' => 'accepted'], 200);
    }

    private function connection(string $account): ?ChannelAccount
    {
        return $this->tenancy->withoutScope(
            fn (): ?ChannelAccount => ChannelAccount::query()
                ->withoutGlobalScope('organization')
                ->where('channel', WhatsApp::CHANNEL)
                ->whereKey($account)
                ->first(),
        );
    }

    /**
     * Meta's `hub.mode`, `hub.verify_token` and `hub.challenge`. PHP turns the
     * dots into underscores in its own reading of the query string, so the
     * raw query string is read first and PHP's names are the fallback.
     *
     * @return array{mode: string, verify_token: string, challenge: string}
     */
    private function hubParameters(Request $request): array
    {
        $raw = [];

        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $raw[urldecode($key)] = urldecode($value);
        }

        $read = static function (string $name) use ($raw, $request): string {
            $value = $raw['hub.'.$name] ?? $request->query('hub_'.$name) ?? $request->query('hub.'.$name);

            return is_string($value) ? $value : '';
        };

        return [
            'mode' => $read('mode'),
            'verify_token' => $read('verify_token'),
            'challenge' => mb_substr($read('challenge'), 0, 512),
        ];
    }

    private function signed(string $raw, string $header, string $secret): bool
    {
        $header = mb_strtolower(trim($header));

        if (! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $header);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function type(array $payload): string
    {
        $kinds = [];

        foreach (is_array($payload['entry'] ?? null) ? $payload['entry'] : [] as $entry) {
            foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];

                if (! empty($value['messages'])) {
                    $kinds['message'] = true;
                }

                if (! empty($value['statuses'])) {
                    $kinds['status'] = true;
                }

                if (empty($value['messages']) && empty($value['statuses']) && is_string($change['field'] ?? null)) {
                    $kinds[$change['field']] = true;
                }
            }
        }

        return mb_substr('whatsapp.'.(implode('+', array_keys($kinds)) ?: 'event'), 0, 80);
    }

    private function plain(string $body, int $status): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
