<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Messaging\Support\Languages;
use App\Domain\Organization\Models\Organization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reading guests in the account's language, and answering them in theirs.
 *
 * The account's choice — which language the inbox translates guest messages
 * into, or not at all — is read by anybody who reads the inbox or the
 * account's settings and changed only by those who change the account. It
 * starts as the account's own language, so nothing about an account changes
 * until somebody picks another.
 *
 * Translating a reply sends nothing: it returns the translation for the
 * person to read and edit, and the ordinary send endpoint carries it to the
 * guest after they confirm. It takes the permission that answers guests, and
 * is throttled, because every call is a request to a model.
 */
class TranslationController extends Controller
{
    public function __construct(private readonly MessageTranslations $translations) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings($this->organization())]);
    }

    public function update(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'translate_into' => ['present', 'nullable', 'string', Rule::in([...array_keys(Languages::NAMES), MessageTranslations::OFF])],
        ]);

        $organization = $this->organization();
        $before = $this->translations->chosen($organization);
        $after = $data['translate_into'];

        // The account's own language is stored as "unset", so it follows the
        // account if its language changes.
        if ($after === $this->translations->accountLanguage($organization)) {
            $after = null;
        }

        if ($before !== $after) {
            $organization->putSetting(MessageTranslations::SETTING, $after);
            $organization->save();

            $audit->record(
                action: 'organization.translation_updated',
                subject: $organization,
                oldValues: ['translate_into' => $before],
                newValues: ['translate_into' => $after],
                description: $after === MessageTranslations::OFF
                    ? 'Stopped translating guest messages.'
                    : sprintf('Guest messages are now translated into %s.', Languages::name($after ?? $this->translations->accountLanguage($organization))),
            );
        }

        $settings = $this->settings($organization);

        return response()->json([
            'message' => $settings['target_language'] === null
                ? 'Guest messages are shown as written.'
                : sprintf('Guest messages will be translated into %s.', $settings['target_language_name']),
            'data' => $settings,
        ]);
    }

    /**
     * The staff member's reply, in the guest's language, to read before
     * sending. `data` is null, with `reason`, when there is nothing to show:
     * no model, the guest's language unknown, or the model unreachable.
     */
    public function translateReply(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
            'language' => ['sometimes', 'nullable', 'string', 'max:12'],
        ]);

        $result = $this->translations->translateReply($conversation, $data['text'], $data['language'] ?? null);

        return response()->json([
            'data' => $result['data'],
            'reason' => $result['reason'],
            // Translating is not sending: the reply goes only when the person
            // confirms it, through the send endpoint.
            'was_sent' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(Organization $organization): array
    {
        $target = $this->translations->target($organization);
        $account = $this->translations->accountLanguage($organization);
        $provider = $this->translations->provider();

        return [
            'translate_into' => $this->translations->chosen($organization) ?? $account,
            'account_language' => $account,
            'account_language_name' => Languages::name($account),
            'target_language' => $target,
            'target_language_name' => Languages::name($target),
            'available' => $provider->isLive(),
            'provider' => $provider->displayName(),
            'reason' => $this->translations->unavailableReason(),
            'languages' => Languages::options(),
        ];
    }
}
