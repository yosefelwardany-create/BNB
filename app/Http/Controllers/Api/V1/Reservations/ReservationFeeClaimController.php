<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reservations;

use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Reservations\Models\ReservationFeeClaimEvidence;
use App\Domain\Reservations\Services\ReservationFeeClaims;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Fees & claims" on a booking: paid late checkouts, extra guests, pets and
 * damage, each with its amount, its photos and whether it was paid.
 *
 * Tracking only, and the screen says so: nothing here charges a guest, and an
 * Airbnb damage claim is filed in Airbnb's Resolution Center. Reading needs
 * the booking's view permission; any change needs `reservations.update` on
 * the booking, which also confines a member to their own properties. Every
 * change is audited by the service.
 *
 * Evidence files are read only through here, after the same checks, never by
 * a link of their own.
 */
class ReservationFeeClaimController extends Controller
{
    /** Where an Airbnb damage claim is filed: on Airbnb, not here. */
    public const AIRBNB_RESOLUTION_CENTER = 'https://www.airbnb.com/resolutions';

    public function __construct(
        private readonly ReservationFeeClaims $claims,
        private readonly AccessControl $access,
    ) {}

    public function index(Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        $claims = ReservationFeeClaim::query()
            ->where('reservation_id', $reservation->getKey())
            ->with(['evidence', 'createdBy', 'statusChangedBy'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Thread photos are offered to people who may read the thread.
        $readsThread = $this->access->allows($this->currentUser(), 'messages.view');

        return response()->json([
            'data' => $claims->map(fn (ReservationFeeClaim $claim): array => $this->present($claim))->values()->all(),
            'meta' => [
                'totals' => array_map(fn (array $row): array => [
                    'currency' => $row['currency'],
                    'pending' => Money::of($row['pending'], $row['currency'])->jsonSerialize(),
                    'paid' => Money::of($row['paid'], $row['currency'])->jsonSerialize(),
                    'waived' => Money::of($row['waived'], $row['currency'])->jsonSerialize(),
                ], $this->claims->totals($claims)),
                'currencies' => $this->claims->currenciesFor($reservation),
                'kinds' => ReservationFeeClaim::KINDS,
                'storage' => [
                    'durable' => AttachmentStorage::isDurable(),
                    'problem' => AttachmentStorage::problem(),
                    'notice' => AttachmentStorage::notice(),
                ],
                'channel' => [
                    'is_airbnb' => $reservation->bookingChannel() === 'airbnb',
                    'resolution_center_url' => self::AIRBNB_RESOLUTION_CENTER,
                ],
                'thread_files' => $readsThread
                    ? $this->claims->threadFiles($reservation)->map(fn (MessageAttachment $file): array => [
                        'id' => $file->getKey(),
                        'conversation_id' => $file->conversation_id,
                        'kind' => $file->kind,
                        'name' => $file->name ?? ($file->kind === MessageAttachment::KIND_IMAGE ? 'Photo' : 'Attachment'),
                        'href' => sprintf('conversations/%s/attachments/%s', $file->conversation_id, $file->getKey()),
                        'thumbnail_href' => $file->kind === MessageAttachment::KIND_IMAGE
                            ? sprintf('conversations/%s/attachments/%s?variant=thumb', $file->conversation_id, $file->getKey())
                            : null,
                    ])->values()->all()
                    : null,
            ],
        ]);
    }

    public function store(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('update', $reservation);

        $claim = $this->claims->create($reservation, $this->validated($request, creating: true), $this->currentUser());

        return response()->json(['data' => $this->present($claim->load(['evidence', 'createdBy']))], 201);
    }

    public function update(Request $request, Reservation $reservation, string $claim): JsonResponse
    {
        $this->authorize('update', $reservation);
        $found = $this->claim($reservation, $claim);

        $this->claims->update($found->setRelation('reservation', $reservation), $this->validated($request, creating: false));

        return response()->json(['data' => $this->present($found->fresh(['evidence', 'createdBy', 'statusChangedBy']))]);
    }

    /**
     * Mark paid, waive (with why), or reopen. Confirmed by the person first:
     * the screen asks, and so does this.
     */
    public function status(Request $request, Reservation $reservation, string $claim): JsonResponse
    {
        $this->authorize('update', $reservation);
        $found = $this->claim($reservation, $claim);

        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(array_keys(ReservationFeeClaim::STATUSES))],
            'waived_reason' => ['nullable', 'string', 'max:500'],
            'paid_at' => ['nullable', 'date'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Confirm the change first.']);

        $this->claims->changeStatus(
            $found,
            $data['status'],
            $data['waived_reason'] ?? null,
            $this->currentUser(),
            isset($data['paid_at']) ? CarbonImmutable::parse($data['paid_at']) : null,
        );

        return response()->json(['data' => $this->present($found->fresh(['evidence', 'createdBy', 'statusChangedBy']))]);
    }

    /**
     * Add a photo or receipt: an upload (`file`), or a file already in the
     * booking's guest thread (`message_attachment_id`), which is pointed at,
     * not copied.
     */
    public function addEvidence(Request $request, Reservation $reservation, string $claim): JsonResponse
    {
        $this->authorize('update', $reservation);
        $found = $this->claim($reservation, $claim);

        $request->validate([
            'file' => ['required_without:message_attachment_id', 'file', 'max:'.intdiv(AttachmentTypes::MAX_BYTES, 1024)],
            'message_attachment_id' => ['required_without:file', 'nullable', 'string'],
        ], [
            'file.max' => sprintf('Files can be up to %d MB each.', intdiv(AttachmentTypes::MAX_BYTES, 1024 * 1024)),
            'file.uploaded' => sprintf('The file could not be uploaded. Files can be up to %d MB each.', intdiv(AttachmentTypes::MAX_BYTES, 1024 * 1024)),
        ]);

        if ($request->hasFile('file')) {
            try {
                $this->claims->upload($found, $request->file('file'), $this->currentUser());
            } catch (AttachmentUnavailable $unavailable) {
                return response()->json(['message' => $unavailable->getMessage()], 503);
            }
        } else {
            // Pointing at a thread's file is reading the thread.
            abort_unless($this->access->allows($this->currentUser(), 'messages.view'), 403, 'Your login cannot read this booking\'s conversation.');

            $this->claims->linkThreadFile($found, (string) $request->input('message_attachment_id'), $this->currentUser());
        }

        return response()->json(['data' => $this->present($found->fresh(['evidence', 'createdBy', 'statusChangedBy']))], 201);
    }

    public function removeEvidence(Reservation $reservation, string $claim, string $evidence): Response
    {
        $this->authorize('update', $reservation);
        $found = $this->claim($reservation, $claim);

        $row = $found->evidence()->whereKey($evidence)->first();
        abort_if($row === null, 404);

        $this->claims->removeEvidence($found, $row);

        return response()->noContent();
    }

    /**
     * The file itself. `?variant=thumb` asks for a photo's small copy;
     * `?download=1` asks to save it rather than open it.
     */
    public function showEvidence(Request $request, Reservation $reservation, string $claim, string $evidence): BaseResponse
    {
        $this->authorize('view', $reservation);
        $found = $this->claim($reservation, $claim);

        $row = $found->evidence()->whereKey($evidence)->first();
        abort_if($row === null, 404);

        // A photo from the guest thread stays as private as the thread.
        abort_if(
            $row->source === ReservationFeeClaimEvidence::SOURCE_THREAD
                && ! $this->access->allows($this->currentUser(), 'messages.view'),
            403,
            'Your login cannot read this booking\'s conversation, where this file came from.',
        );

        try {
            $file = $this->claims->open($row, $request->query('variant') === 'thumb');
        } catch (AttachmentUnavailable $unavailable) {
            return response()->json(['message' => $unavailable->getMessage()], $unavailable->retryable ? 503 : ($unavailable->gone ? 410 : 404));
        }

        $name = str_replace(['/', '\\'], '_', $file['name']);
        $inline = $request->query('download') === null && in_array($file['mime'], AttachmentTypes::INLINE_MIMES, true);
        $headers = [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                trim((string) preg_replace('/[^\x20-\x7E]|["\\\\%\/]/', '_', $name)) ?: 'evidence',
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($file['contents'] !== null) {
            return response($file['contents'], 200, $headers + ['Content-Length' => (string) strlen($file['contents'])]);
        }

        // A turnover's media stays on the disk task media is kept on.
        $disk = isset($file['disk']) ? Storage::disk($file['disk']) : AttachmentStorage::disk();
        $stream = $disk->readStream((string) $file['path']);
        abort_if($stream === null || $stream === false, 404, 'This file is no longer kept here.');

        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers);
    }

    private function claim(Reservation $reservation, string $id): ReservationFeeClaim
    {
        $claim = ReservationFeeClaim::query()
            ->where('reservation_id', $reservation->getKey())
            ->whereKey($id)
            ->first();

        abort_if($claim === null, 404);

        return $claim;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'kind' => [$presence, 'string', Rule::in(array_keys(ReservationFeeClaim::KINDS))],
            'description' => [$presence, 'string', 'max:255'],
            // Minor units, and never a refund dressed as a fee.
            'amount' => [$presence, 'integer', 'min:1', 'max:100000000'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ReservationFeeClaim $claim): array
    {
        $base = sprintf('reservations/%s/fee-claims/%s/evidence', $claim->reservation_id, $claim->getKey());

        return [
            'id' => $claim->getKey(),
            'reservation_id' => $claim->reservation_id,
            'kind' => $claim->kind,
            'kind_label' => ReservationFeeClaim::KINDS[$claim->kind] ?? $claim->kind,
            'description' => $claim->description,
            'amount' => $claim->money()->jsonSerialize(),
            'status' => $claim->status,
            'status_label' => ReservationFeeClaim::STATUSES[$claim->status] ?? $claim->status,
            'paid_at' => $claim->paid_at?->toIso8601String(),
            'waived_reason' => $claim->waived_reason,
            'notes' => $claim->notes,
            'created_by' => $claim->createdBy?->fullName(),
            'created_at' => $claim->created_at?->toIso8601String(),
            'status_changed_by' => $claim->relationLoaded('statusChangedBy') ? $claim->statusChangedBy?->fullName() : null,
            'status_changed_at' => $claim->status_changed_at?->toIso8601String(),
            'evidence' => $claim->evidence->map(fn (ReservationFeeClaimEvidence $file): array => [
                'id' => $file->getKey(),
                'kind' => $file->kind,
                'source' => $file->source,
                'name' => $file->name ?? 'Evidence',
                'mime_type' => $file->mime_type,
                'size' => $file->size_bytes,
                'href' => $base.'/'.$file->getKey(),
                'thumbnail_href' => $file->kind === ReservationFeeClaimEvidence::KIND_IMAGE ? $base.'/'.$file->getKey().'?variant=thumb' : null,
            ])->values()->all(),
        ];
    }
}
