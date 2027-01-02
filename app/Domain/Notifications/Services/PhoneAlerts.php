<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Services;

use App\Domain\Notifications\Models\Notification;
use App\Domain\Notifications\Models\PushDevice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Shows a notification on somebody's phones, through Expo's push service,
 * which passes it to Apple or Google.
 *
 * Expo answers twice: at once with a ticket, and minutes later with a receipt
 * that says whether Apple or Google took it. Both can say the app is gone from
 * the phone, which removes the phone.
 */
final class PhoneAlerts
{
    private const URL = 'https://exp.host/--/api/v2/push/';

    /** An alert that could not be delivered by then is no longer worth showing. */
    private const EXPIRES_SECONDS = 2 * 3600;

    /** The Android channel the app creates (mobile/src/lib/alerts.ts). */
    private const CHANNEL = 'checks';

    /**
     * @param  array<string, string|null>  $data  what the app opens
     * @return array<string, string> receipt id => phone id
     */
    public function send(Notification $notification, array $data): array
    {
        $phones = PushDevice::query()->signedIn()->where('user_id', $notification->user_id)->orderBy('id')->limit(20)->get();

        if ($phones->isEmpty()) {
            return [];
        }

        $tickets = $this->ask('send', $phones->map(fn (PushDevice $phone): array => [
            'to' => $phone->token,
            'title' => Str::limit($notification->title, 180),
            'body' => Str::limit((string) $notification->body, 400),
            'data' => $data,
            'sound' => 'default',
            'priority' => 'high',
            'ttl' => self::EXPIRES_SECONDS,
            'channelId' => self::CHANNEL,
        ])->all());

        $receipts = [];

        foreach ($phones->values() as $index => $phone) {
            $ticket = (array) ($tickets[$index] ?? []);

            if (($ticket['status'] ?? null) === 'ok' && isset($ticket['id'])) {
                $receipts[(string) $ticket['id']] = (string) $phone->getKey();
            } else {
                $this->refused((string) $phone->getKey(), $ticket);
            }
        }

        return $receipts;
    }

    /** @param array<string, string> $receipts receipt id => phone id */
    public function confirm(array $receipts): void
    {
        foreach ($this->ask('getReceipts', ['ids' => array_keys($receipts)]) as $id => $receipt) {
            if (isset($receipts[$id]) && ((array) $receipt)['status'] !== 'ok') {
                $this->refused($receipts[$id], (array) $receipt);
            }
        }
    }

    /**
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    private function ask(string $what, array $body): array
    {
        return (array) Http::acceptJson()->timeout(15)->post(self::URL.$what, $body)->throw()->json('data', []);
    }

    /** @param array<string, mixed> $answer */
    private function refused(string $phoneId, array $answer): void
    {
        $why = data_get($answer, 'details.error');

        if ($why === 'DeviceNotRegistered') {
            PushDevice::query()->whereKey($phoneId)->delete();

            return;
        }

        // Expo's own message can quote the phone's address, so only its code is kept.
        Log::warning('A phone alert was not delivered.', ['push_device_id' => $phoneId, 'error' => $why ?? 'unknown']);
    }
}
