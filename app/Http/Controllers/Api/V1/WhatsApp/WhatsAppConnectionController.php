<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\WhatsApp;

use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Users\Services\AccessControl;
use App\Domain\WhatsApp\Services\WhatsAppConnections;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The organization's WhatsApp Business number.
 *
 * Saving asks Meta first and writes nothing when Meta refuses. The access
 * token, app secret and verify token go in and never come back out: every
 * answer here says only whether each one is saved.
 */
class WhatsAppConnectionController extends Controller
{
    public function __construct(
        private readonly WhatsAppConnections $connections,
        private readonly AccessControl $access,
    ) {}

    public function show(): JsonResponse
    {
        return $this->answer($this->connections->current());
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorize('create', ChannelAccount::class);

        // Each secret is needed once; after that, left blank keeps the saved one.
        $saved = $this->connections->current()?->credentials ?? [];
        $secret = static fn (string $key, int $max): array => [
            is_string($saved[$key] ?? null) && $saved[$key] !== '' ? 'sometimes' : 'required',
            'nullable', 'string', 'max:'.$max,
        ];

        $data = $request->validate([
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'business_account_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'access_token' => $secret('access_token', 2048),
            'app_secret' => $secret('app_secret', 255),
            'verify_token' => $secret('verify_token', 255),
            'default_property_id' => [
                'sometimes', 'nullable', 'string',
                Rule::exists('properties', 'id')
                    ->where('organization_id', $this->organization()->getKey())
                    ->whereNull('deleted_at'),
            ],
        ], [
            'phone_number_id.required' => 'Enter the phone number ID.',
            'business_account_id.required' => 'Enter the WhatsApp Business Account ID.',
            'access_token.required' => 'Enter the access token.',
            'app_secret.required' => 'Enter the app secret.',
            'verify_token.required' => 'Enter the verify token.',
            'phone_number_id.regex' => 'The phone number ID is the long number Meta shows under WhatsApp > API Setup, digits only.',
            'business_account_id.regex' => 'The WhatsApp Business Account ID is the long number Meta shows under WhatsApp > API Setup, digits only.',
            'default_property_id.exists' => 'Choose one of your properties.',
        ]);

        // A member kept to some properties may only send unmatched senders
        // to one of theirs.
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());
        $property = $data['default_property_id'] ?? null;

        if ($restricted !== null && $property !== null && ! in_array($property, $restricted, true)) {
            throw ValidationException::withMessages(['default_property_id' => ['Choose one of your properties.']]);
        }

        return $this->answer($this->connections->save($this->currentUser(), $data));
    }

    public function check(): JsonResponse
    {
        $account = $this->connections->current();

        if ($account === null || $account->status === ChannelAccount::STATUS_DISCONNECTED) {
            return response()->json(['message' => 'WhatsApp is not connected.'], 404);
        }

        $this->authorize('update', $account);

        return $this->answer($this->connections->check($account));
    }

    public function destroy(): JsonResponse
    {
        $account = $this->connections->current();

        if ($account !== null && $account->status !== ChannelAccount::STATUS_DISCONNECTED) {
            $this->authorize('disconnect', $account);
            $account = $this->connections->disconnect($account);
        }

        return $this->answer($account);
    }

    private function answer(?ChannelAccount $account): JsonResponse
    {
        return response()->json(['data' => $this->connections->present($account, $this->currentUser())]);
    }
}
