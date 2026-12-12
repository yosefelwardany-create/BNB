<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\AlternativeListings;
use App\Domain\Messaging\Services\ConversationStay;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The inbox's tools beside a thread: the stay it is about, other listings to
 * suggest, and translation for this one chat.
 *
 * All of them are for whoever may read the thread (`messages.view` and the
 * conversation's property in their reach). None sends anything to a guest:
 * a link or a suggestion goes into the composer, and the person sends it.
 *
 * Translating one chat is a reading choice, not an account setting: it
 * changes how this thread is shown to everybody who reads it, and queues the
 * translation of its recent guest messages. That is why reading the thread
 * is enough to switch it, while the account's own choice stays with those
 * who change the account.
 */
class ConversationStayController extends Controller
{
    public function __construct(
        private readonly ConversationStay $stays,
        private readonly AlternativeListings $alternatives,
        private readonly MessageTranslations $translations,
    ) {}

    public function show(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->stays->describe($conversation, $this->currentUser())]);
    }

    /**
     * The account's other listings that can be booked for the dates, priced,
     * each with its link and a suggestion to put in the reply. The dates and
     * guests start as the conversation's; the person may change them.
     */
    public function alternatives(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate([
            'check_in' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'check_out' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'guests' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $defaults = $this->stays->defaults($conversation);
        $checkIn = $data['check_in'] ?? $defaults['check_in'] ?? null;
        $checkOut = $data['check_out'] ?? $defaults['check_out'] ?? null;
        $guests = (int) ($data['guests'] ?? $defaults['guests'] ?? 1);

        if ($checkIn === null || $checkOut === null) {
            throw ValidationException::withMessages([
                'check_in' => 'Choose the guest’s dates to look for another listing.',
            ]);
        }

        $from = CarbonImmutable::parse($checkIn);
        $to = CarbonImmutable::parse($checkOut);
        $nights = (int) $from->diffInDays($to, false);

        if ($nights < 1) {
            throw ValidationException::withMessages(['check_out' => 'Check-out must be after check-in.']);
        }

        if ($nights > AlternativeListings::MAX_NIGHTS) {
            throw ValidationException::withMessages([
                'check_out' => sprintf('Look for stays of at most %d nights here.', AlternativeListings::MAX_NIGHTS),
            ]);
        }

        return response()->json(['data' => $this->alternatives->find(
            $conversation,
            $this->organization(),
            $this->currentUser(),
            $from,
            $to,
            $guests,
        )]);
    }

    /**
     * Translate this chat, or stop. Stored only where it differs from the
     * account, so a chat switched back follows the account again. Turning it
     * on queues the thread's recent guest messages; nothing is sent.
     */
    public function translation(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $organization = $this->organization();
        $enabled = (bool) $data['enabled'];
        $mode = $this->translations->chatModeFor($organization, $enabled);

        if ($conversation->getAttribute('translation_mode') !== $mode) {
            // Written directly: a reading choice, not activity on the thread,
            // so the conversation's own timestamps and events are left alone.
            Conversation::query()->whereKey($conversation->getKey())->update(['translation_mode' => $mode]);
            $conversation->setAttribute('translation_mode', $mode);
            $conversation->syncOriginalAttribute('translation_mode');
        }

        $target = $this->translations->targetFor($organization, $conversation);
        $queued = $target === null ? 0 : $this->translations->queueForThread($conversation);

        return response()->json([
            'message' => $target === null
                ? 'This chat is shown as written.'
                : 'This chat is translated. Recent guest messages are being translated now.',
            'data' => [
                'enabled' => $target !== null,
                'chat_mode' => $mode,
                'account_enabled' => $this->translations->target($organization) !== null,
                'target_language' => $target,
                'queued' => $queued,
                'model_available' => $this->translations->available(),
                'model_reason' => $this->translations->unavailableReason(),
            ],
            'was_sent' => false,
        ]);
    }
}
