<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Exceptions\WhatsAppRequestException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Meta's Graph API, for the WhatsApp Business Platform (Cloud API).
 *
 * Every call carries the organization's own access token, given by the
 * caller and never kept, logged or put into an error here. A refusal becomes
 * a {@see WhatsAppRequestException} with Meta's error code and a sentence a
 * person can read; anything that echoes the token back is cleaned first.
 *
 * Writes (sending, uploading, subscribing) stop when outbound integrations
 * are switched off for the environment, as the channel clients do; reads go
 * ahead.
 */
class WhatsAppClient
{
    /**
     * Where Meta serves a media file's bytes from. The bearer token is sent
     * with the download, so it is never sent anywhere else.
     */
    private const MEDIA_HOSTS = ['fbsbx.com', 'facebook.com', 'fbcdn.net', 'whatsapp.net', 'whatsapp.com'];

    /**
     * Meta's codes for "not now": throttling, a temporary error, a busy
     * service. Trying again later can work.
     */
    private const TRANSIENT_CODES = [1, 2, 4, 17, 32, 341, 613, 80007, 130429, 131000, 131016, 131048, 131056, 133004];

    public function graphUrl(string $path): string
    {
        $base = rtrim((string) config('services.whatsapp.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.whatsapp.graph_version', 'v23.0'), '/');

        return $base.'/'.$version.'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws WhatsAppRequestException
     */
    public function get(string $token, string $path, array $query = []): array
    {
        return $this->call($token, fn (PendingRequest $http): Response => $http->get($this->graphUrl($path), $query));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws WhatsAppRequestException
     */
    public function post(string $token, string $path, array $body = []): array
    {
        $this->refuseWhenOutboundIsOff();

        return $this->call($token, fn (PendingRequest $http): Response => $http->asJson()->post($this->graphUrl($path), $body));
    }

    /**
     * Upload a file to the number's media store, for a message to carry by id.
     *
     * @return array<string, mixed>
     *
     * @throws WhatsAppRequestException
     */
    public function upload(string $token, string $path, string $contents, string $name, string $mime): array
    {
        $this->refuseWhenOutboundIsOff();

        return $this->call($token, fn (PendingRequest $http): Response => $http
            ->attach('file', $contents, $name, ['Content-Type' => $mime])
            ->post($this->graphUrl($path), ['messaging_product' => 'whatsapp', 'type' => $mime]));
    }

    /**
     * A media file's bytes, from the short-lived address Meta gave for it.
     *
     * @return array{contents: string, mime_type: ?string}
     *
     * @throws WhatsAppRequestException
     */
    public function download(string $token, string $url, int $maxBytes): array
    {
        if (! $this->isMetaMediaUrl($url)) {
            throw new WhatsAppRequestException('WhatsApp gave a download address that is not Meta\'s, so the file was not opened.');
        }

        try {
            $response = Http::withToken($token)
                ->timeout(60)
                ->connectTimeout(10)
                ->withOptions(['allow_redirects' => false])
                ->get($url);
        } catch (ConnectionException) {
            throw new WhatsAppRequestException('Meta could not be reached for this file just now. Try again in a minute.', retryable: true);
        }

        if (! $response->successful()) {
            throw $this->failure($response, $token);
        }

        $contents = $response->body();

        if (strlen($contents) > $maxBytes) {
            throw new WhatsAppRequestException(sprintf('This file is larger than %d MB, so it is not kept here. Open it on WhatsApp.', intdiv($maxBytes, 1024 * 1024)));
        }

        $type = $response->header('Content-Type');

        return ['contents' => $contents, 'mime_type' => $type === '' ? null : trim(explode(';', $type)[0])];
    }

    public function isMetaMediaUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! is_string($parts['host'] ?? null)
            || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }

        $host = mb_strtolower($parts['host']);

        foreach (self::MEDIA_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Closure(PendingRequest): Response  $send
     * @return array<string, mixed>
     *
     * @throws WhatsAppRequestException
     */
    private function call(string $token, Closure $send): array
    {
        try {
            $response = $send(Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('services.whatsapp.timeout', 20))
                ->connectTimeout(10)
                ->withOptions(['allow_redirects' => false]));
        } catch (ConnectionException) {
            throw new WhatsAppRequestException('Meta could not be reached just now. Try again in a minute.', retryable: true);
        }

        if (! $response->successful()) {
            throw $this->failure($response, $token);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /**
     * Meta's refusal as a sentence: its own title and details, with its code
     * kept beside it for the callers that act on one (a closed window, a
     * token Meta no longer accepts).
     */
    private function failure(Response $response, string $token): WhatsAppRequestException
    {
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];
        $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;
        $subcode = is_numeric($error['error_subcode'] ?? null) ? (int) $error['error_subcode'] : null;
        $status = $response->status();

        $title = $error['error_user_title'] ?? $error['message'] ?? null;
        $title = is_string($title) ? trim((string) preg_replace('/^\(#\d+\)\s*/', '', $title)) : '';
        $details = $error['error_data']['details'] ?? $error['error_user_msg'] ?? null;
        $details = is_string($details) ? trim($details) : '';

        $sentence = match (true) {
            $title === '' && $details === '' => sprintf('Meta answered with an error (HTTP %d).', $status),
            $details === '' || str_contains($title, $details) => $title,
            $title === '' => $details,
            default => rtrim($title, '.').'. '.$details,
        };

        // Nothing Meta sends back is allowed to carry the token onward.
        if ($token !== '') {
            $sentence = str_replace($token, '[token]', $sentence);
        }

        return new WhatsAppRequestException(
            Str::limit($sentence, 230, '...'),
            metaCode: $code,
            metaSubcode: $subcode,
            httpStatus: $status,
            retryable: $status >= 500 || $status === 429 || in_array($code, self::TRANSIENT_CODES, true),
        );
    }

    private function refuseWhenOutboundIsOff(): void
    {
        if (! config('pms.outbound.enabled', true)) {
            throw new WhatsAppRequestException('Outbound WhatsApp messages are disabled in this environment (OUTBOUND_INTEGRATIONS_ENABLED=false).');
        }
    }
}
