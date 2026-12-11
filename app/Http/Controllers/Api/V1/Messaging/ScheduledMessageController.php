<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\ScheduledMessage;
use App\Domain\Messaging\Services\MessageTranslations;
use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Http\Resources\ScheduledMessageResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Messages queued in a thread for a set date and time.
 *
 * Queuing one takes the same permission as sending, because it is sending,
 * later. It can be changed or cancelled while it waits; once it has gone, or
 * been cancelled, it is history and stays as it is.
 */
class ScheduledMessageController extends Controller
{
    public function index(Conversation $conversation): AnonymousResourceCollection
    {
        $this->authorize('view', $conversation);

        // Waiting ones first, soonest first; then what became of the rest.
        return ScheduledMessageResource::collection(
            $conversation->hasMany(ScheduledMessage::class)->getQuery()
                ->with(['creator', 'template:id,name'])
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderBy('send_at')
                ->limit(100)
                ->get(),
        );
    }

    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
            'send_at' => ['required_without:timing', 'nullable', 'date'],
            'timing' => ['required_without:send_at', 'nullable', 'array'],
            // Written in the account's language and scheduled in the guest's:
            // `body` is the translation the person read; this keeps theirs.
            'translation' => ['sometimes', 'nullable', 'array'],
            'translation.original' => ['required_with:translation', 'string', 'max:20000'],
            'translation.source_language' => ['required_with:translation', 'string', 'max:12'],
            'translation.target_language' => ['required_with:translation', 'string', 'max:12'],
            'translation.provider' => ['sometimes', 'nullable', 'string', 'max:40'],
            'translation.edited' => ['sometimes', 'boolean'],
        ]);

        [$sendAt, $timing] = $this->when($conversation, $data);

        $scheduled = ScheduledMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->getKey(),
            'created_by_id' => $this->currentUser()->getKey(),
            'body' => $data['body'],
            'send_at' => $sendAt,
            'timing' => $timing?->toArray(),
            // A rule about the stay follows the stay: kept with the booking
            // it was worked out from.
            'reservation_id' => $timing?->needsStay() === true ? $conversation->reservation_id : null,
            'translation' => isset($data['translation'])
                ? MessageTranslations::sentRecord($data['translation'], (string) $this->currentUser()->getKey())
                : null,
        ]);

        return (new ScheduledMessageResource($scheduled->load('creator')))->response()->setStatusCode(201);
    }

    /**
     * The quick choices, each worked out to a moment for this thread.
     *
     * A choice that cannot be used here (no booking, or the moment has gone)
     * comes back with the reason instead of a time, so the picker can say so.
     */
    public function options(Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $reservation = $this->stay($conversation);
        $zone = $this->timezone($conversation);
        $now = CarbonImmutable::now();

        $options = [];

        foreach (ScheduleTiming::quickPicks() as $key => $pick) {
            $timing = ScheduleTiming::fromArray($pick['timing']);
            $moment = $timing->momentFor($reservation, $zone, $now);

            $unavailable = match (true) {
                $timing->needsStay() && $reservation === null => 'This conversation has no booking with dates.',
                $moment === null => 'It cannot be worked out for this conversation.',
                $moment->lessThanOrEqualTo($now) => 'That time has already passed.',
                default => null,
            };

            $options[] = [
                'key' => $key,
                'label' => $pick['label'],
                'timing' => $timing->toArray(),
                'description' => $timing->describe(),
                'send_at' => $unavailable === null ? $moment?->toIso8601String() : null,
                'unavailable' => $unavailable,
            ];
        }

        return response()->json([
            'data' => $options,
            'meta' => [
                'timezone' => $zone,
                'check_in' => $reservation?->check_in_date?->toDateString(),
                'check_out' => $reservation?->check_out_date?->toDateString(),
            ],
        ]);
    }

    /**
     * A rule somebody wrote, worked out before they save it.
     */
    public function preview(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $data = $request->validate(['timing' => ['required', 'array']]);

        [$sendAt, $timing] = $this->when($conversation, $data);

        return response()->json(['data' => [
            'send_at' => $sendAt->toIso8601String(),
            'label' => $timing?->describe(),
            'timezone' => $this->timezone($conversation),
        ]]);
    }

    public function update(Request $request, ScheduledMessage $scheduledMessage): JsonResponse|ScheduledMessageResource
    {
        $this->authorize('send', $scheduledMessage->conversation);

        if (! $scheduledMessage->isPending()) {
            return $this->tooLate($scheduledMessage);
        }

        $data = $request->validate([
            'body' => ['sometimes', 'string', 'max:20000'],
            'send_at' => ['sometimes', 'date'],
            'timing' => ['sometimes', 'array'],
        ]);

        if (array_key_exists('body', $data)) {
            $scheduledMessage->body = $data['body'];

            // Scheduled in translation and then reworded: the words that go
            // are no longer the translation of what was first written.
            if (is_array($scheduledMessage->translation) && $scheduledMessage->isDirty('body')) {
                $scheduledMessage->translation = ['edited' => true] + $scheduledMessage->translation;
            }
        }

        if (array_key_exists('timing', $data) || array_key_exists('send_at', $data)) {
            [$sendAt, $timing] = $this->when($scheduledMessage->conversation, $data);

            // An exact time chosen by hand no longer follows the stay.
            $scheduledMessage->forceFill([
                'send_at' => $sendAt,
                'timing' => $timing?->toArray(),
                'reservation_id' => $timing?->needsStay() === true
                    ? $scheduledMessage->conversation->reservation_id
                    : $scheduledMessage->reservation_id,
            ]);
        }

        // Somebody changed it by hand: a template or a changed booking will
        // not overwrite their words or their time.
        if ($scheduledMessage->isDirty()) {
            $scheduledMessage->edited_at = CarbonImmutable::now();
        }

        $scheduledMessage->save();

        return new ScheduledMessageResource($scheduledMessage->load(['creator', 'template:id,name']));
    }

    public function cancel(ScheduledMessage $scheduledMessage): JsonResponse|ScheduledMessageResource
    {
        $this->authorize('send', $scheduledMessage->conversation);

        // Claimed in one statement, so a cancel and the scheduler picking it
        // up at the same moment cannot both win.
        $claimed = ScheduledMessage::query()
            ->whereKey($scheduledMessage->getKey())
            ->where('status', ScheduledMessage::STATUS_PENDING)
            ->update([
                'status' => ScheduledMessage::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by_id' => $this->currentUser()->getKey(),
            ]);

        if ($claimed === 0) {
            return $this->tooLate($scheduledMessage->fresh());
        }

        return new ScheduledMessageResource($scheduledMessage->fresh()->load('creator'));
    }

    /**
     * The moment a message goes, from an exact time or a rule.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: CarbonImmutable, 1: ScheduleTiming|null}
     *
     * @throws ValidationException
     */
    private function when(Conversation $conversation, array $data): array
    {
        $timing = null;

        if (isset($data['timing']) && is_array($data['timing'])) {
            try {
                $timing = ScheduleTiming::fromArray($data['timing']);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['timing' => $e->getMessage()]);
            }

            $reservation = $this->stay($conversation);

            if ($timing->needsStay() && $reservation === null) {
                throw ValidationException::withMessages(['timing' => 'This conversation has no booking with dates.']);
            }

            $sendAt = $timing->momentFor($reservation, $this->timezone($conversation));
        } else {
            $sendAt = CarbonImmutable::parse((string) $data['send_at']);
        }

        if ($sendAt === null) {
            throw ValidationException::withMessages(['timing' => 'It cannot be worked out for this conversation.']);
        }

        if ($sendAt->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw ValidationException::withMessages([
                $timing === null ? 'send_at' : 'timing' => $timing === null ? 'Choose a time in the future.' : 'That time has already passed.',
            ]);
        }

        if ($sendAt->greaterThan(CarbonImmutable::now()->addYear())) {
            throw ValidationException::withMessages([
                $timing === null ? 'send_at' : 'timing' => 'Choose a time within the next year.',
            ]);
        }

        return [$sendAt->utc(), $timing];
    }

    /** The booking a stay rule counts from, if the thread has one with dates. */
    private function stay(Conversation $conversation): ?Reservation
    {
        $reservation = $conversation->reservation()->with('property')->first();

        return $reservation !== null && $reservation->check_in_date !== null && $reservation->property !== null
            ? $reservation
            : null;
    }

    /** The clock the thread's times are read on. */
    private function timezone(Conversation $conversation): string
    {
        return $conversation->property?->timezone
            ?: ($this->stay($conversation)?->property?->timezone ?: (string) config('app.timezone'));
    }

    private function tooLate(ScheduledMessage $scheduled): JsonResponse
    {
        return response()->json([
            'message' => match ($scheduled->status) {
                ScheduledMessage::STATUS_CANCELLED => 'This message was cancelled.',
                ScheduledMessage::STATUS_SENT => 'This message has already been sent.',
                default => 'This message is being sent or could not be sent, so it can no longer be changed.',
            },
            'data' => (new ScheduledMessageResource($scheduled))->resolve(),
        ], 409);
    }
}
