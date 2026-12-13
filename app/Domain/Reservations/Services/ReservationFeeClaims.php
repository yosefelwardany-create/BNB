<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Services;

use App\Domain\Accounting\Services\AccountCurrencies;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Messaging\Exceptions\AttachmentUnavailable;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentEntry;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Messaging\Support\AttachmentTypes;
use App\Domain\Operations\Models\Task;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Organization\Models\Organization;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Reservations\Models\ReservationFeeClaimEvidence;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Extra fees and damage claims on a booking, and the photos behind them.
 *
 * Tracking only. Nothing here charges a guest, refunds one, or tells a
 * channel anything: "paid" is a person recording that the money arrived, and
 * an Airbnb damage claim is filed in Airbnb's Resolution Center. Every change
 * is written to the audit trail with who made it.
 *
 * Money is minor units of the claim's own currency: the booking's, or one
 * the account keeps under Settings > Currencies. Totals are per currency and
 * never added across currencies.
 *
 * Evidence is kept the way the inbox keeps a message's files: on the private
 * `attachments` disk ({@see AttachmentStorage}), read back only through the
 * API after its checks, with the same warning while that disk is the
 * server's own and a deploy would lose it. A photo already in the guest's
 * thread is pointed at, not copied.
 */
class ReservationFeeClaims
{
    /** Photos and receipts behind one claim. */
    public const MAX_EVIDENCE = 12;

    /** What evidence may be: photos and PDFs. */
    private const EVIDENCE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'pdf'];

    private const THUMBNAIL_FROM_BYTES = 200 * 1024;

    private const THUMBNAIL_EDGE = 480;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AccountCurrencies $currencies,
        private readonly MessageAttachments $attachments,
    ) {}

    /**
     * The currencies a claim on this booking may be in: the booking's own,
     * then the account's list.
     *
     * @return list<string>
     */
    public function currenciesFor(Reservation $reservation): array
    {
        $organization = Organization::query()->find($reservation->organization_id);
        $own = strtoupper((string) ($reservation->currency ?: $reservation->property?->currency ?: 'CAD'));

        return array_values(array_unique(array_merge(
            [$own],
            $organization === null ? [] : $this->currencies->codes($organization),
        )));
    }

    /**
     * @param  array{kind: string, description: string, amount: int, currency?: string|null, notes?: string|null}  $data
     */
    public function create(Reservation $reservation, array $data, User $user): ReservationFeeClaim
    {
        $currency = $this->currency($reservation, $data['currency'] ?? null);

        return DB::transaction(function () use ($reservation, $data, $currency, $user): ReservationFeeClaim {
            $claim = ReservationFeeClaim::query()->create([
                'organization_id' => $reservation->organization_id,
                'reservation_id' => $reservation->getKey(),
                'kind' => $data['kind'],
                'description' => $data['description'],
                'amount' => $data['amount'],
                'currency' => $currency,
                'notes' => $data['notes'] ?? null,
                'status' => ReservationFeeClaim::PENDING,
                'created_by_id' => $user->getKey(),
            ]);

            $this->audit->record(
                action: 'reservation.fee_claim.created',
                subject: $claim,
                newValues: $this->auditable($claim),
                description: sprintf('%s recorded on the booking: %s', ReservationFeeClaim::KINDS[$claim->kind], $claim->money()),
                context: ['reservation_id' => $reservation->getKey()],
            );

            return $claim;
        });
    }

    /**
     * Change what a claim says. The amount, currency and kind of one already
     * paid or waived are the record of what happened: reopen it first.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(ReservationFeeClaim $claim, array $data): ReservationFeeClaim
    {
        $money = array_intersect_key($data, array_flip(['kind', 'amount', 'currency']));

        if (! $claim->isPending()) {
            foreach ($money as $field => $value) {
                if ((string) $value !== (string) $claim->getAttribute($field)) {
                    throw ValidationException::withMessages([$field => sprintf(
                        'This is already %s, so its amount, currency and kind stay as recorded. Reopen it to change them.',
                        $claim->status,
                    )]);
                }
            }
        }

        if (array_key_exists('currency', $data)) {
            $data['currency'] = $this->currency($claim->reservation, $data['currency']);
        }

        $before = $this->auditable($claim);
        $claim->fill(array_intersect_key($data, array_flip(['kind', 'description', 'amount', 'currency', 'notes'])));

        if (! $claim->isDirty()) {
            return $claim;
        }

        $claim->save();

        $this->audit->record(
            action: 'reservation.fee_claim.updated',
            subject: $claim,
            oldValues: array_intersect_key($before, $claim->getChanges()),
            newValues: array_intersect_key($this->auditable($claim), $claim->getChanges()),
            context: ['reservation_id' => $claim->reservation_id],
        );

        return $claim;
    }

    /**
     * Mark paid, waive (with why), or reopen.
     *
     * Pending goes to paid or waived; either goes back to pending. Paid is
     * never turned into waived in one step, so the record cannot quietly say
     * a fee nobody received was never asked for.
     */
    public function changeStatus(ReservationFeeClaim $claim, string $status, ?string $reason, User $user, ?CarbonImmutable $paidAt = null): ReservationFeeClaim
    {
        if ($claim->status === $status) {
            throw ValidationException::withMessages(['status' => sprintf('This is already %s.', strtolower(ReservationFeeClaim::STATUSES[$status]))]);
        }

        $allowed = $claim->isPending()
            ? [ReservationFeeClaim::PAID, ReservationFeeClaim::WAIVED]
            : [ReservationFeeClaim::PENDING];

        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => sprintf(
                'A %s fee cannot be marked %s directly. Reopen it first.',
                $claim->status,
                $status,
            )]);
        }

        if ($status === ReservationFeeClaim::WAIVED && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['waived_reason' => 'Say why it is waived, for the record.']);
        }

        $before = $this->auditable($claim);
        $now = CarbonImmutable::now();

        $claim->forceFill([
            'status' => $status,
            'paid_at' => $status === ReservationFeeClaim::PAID ? ($paidAt ?? $now) : null,
            'waived_reason' => $status === ReservationFeeClaim::WAIVED ? trim((string) $reason) : null,
            'status_changed_by_id' => $user->getKey(),
            'status_changed_at' => $now,
        ])->save();

        $this->audit->record(
            action: 'reservation.fee_claim.'.match ($status) {
                ReservationFeeClaim::PAID => 'paid',
                ReservationFeeClaim::WAIVED => 'waived',
                default => 'reopened',
            },
            subject: $claim,
            oldValues: ['status' => $before['status'], 'paid_at' => $before['paid_at'], 'waived_reason' => $before['waived_reason']],
            newValues: ['status' => $claim->status, 'paid_at' => $claim->paid_at?->toIso8601String(), 'waived_reason' => $claim->waived_reason],
            description: sprintf('%s marked %s: %s', ReservationFeeClaim::KINDS[$claim->kind], strtolower(ReservationFeeClaim::STATUSES[$status]), $claim->money()),
            context: ['reservation_id' => $claim->reservation_id],
        );

        return $claim;
    }

    /**
     * A photo or receipt uploaded for a claim, kept on the private disk.
     *
     * @throws ValidationException
     * @throws AttachmentUnavailable when files cannot be kept at all
     */
    public function upload(ReservationFeeClaim $claim, UploadedFile $file, User $user): ReservationFeeClaimEvidence
    {
        $problem = AttachmentStorage::problem();

        if ($problem !== null) {
            throw new AttachmentUnavailable($problem);
        }

        $this->assertRoom($claim);

        $name = $this->cleanName($file->getClientOriginalName());
        $extension = AttachmentTypes::extensionOf($name);
        $real = $file->getRealPath();
        $sniffed = is_string($real) && $real !== '' ? (new finfo(FILEINFO_MIME_TYPE))->file($real) : false;
        $sniffed = is_string($sniffed) ? $sniffed : null;

        if (! in_array($extension, self::EVIDENCE_EXTENSIONS, true) || ! AttachmentTypes::allowsUpload($extension, $sniffed)) {
            throw ValidationException::withMessages(['file' => sprintf(
                '%s is not a photo or a PDF. Evidence can be photos (JPEG, PNG, GIF, WebP, HEIC) or PDFs.',
                $name,
            )]);
        }

        $path = sprintf('organizations/%s/reservations/%s/fee-claims/%s', $claim->organization_id, $claim->reservation_id, Str::random(40));

        if (AttachmentStorage::disk()->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new AttachmentUnavailable('The file could not be kept just now. Try again in a moment.', true);
        }

        $mime = AttachmentTypes::servedType($sniffed, $name);

        $evidence = ReservationFeeClaimEvidence::query()->create([
            'organization_id' => $claim->organization_id,
            'fee_claim_id' => $claim->getKey(),
            'source' => ReservationFeeClaimEvidence::SOURCE_UPLOAD,
            'kind' => in_array($mime, AttachmentTypes::IMAGE_MIMES, true) ? ReservationFeeClaimEvidence::KIND_IMAGE : ReservationFeeClaimEvidence::KIND_FILE,
            'name' => $name,
            'mime_type' => $mime,
            'size_bytes' => $file->getSize(),
            'disk' => AttachmentStorage::DISK,
            'path' => $path,
            'added_by_id' => $user->getKey(),
        ]);

        $this->recordEvidence($claim, $evidence, 'added');

        return $evidence;
    }

    /**
     * A photo already in this booking's guest thread, as evidence: pointed
     * at, not copied, and read the way the thread reads it.
     *
     * @throws ValidationException
     */
    public function linkThreadFile(ReservationFeeClaim $claim, string $attachmentId, User $user): ReservationFeeClaimEvidence
    {
        $this->assertRoom($claim);

        $row = MessageAttachment::query()
            ->whereKey($attachmentId)
            // On a message: one still waiting in a composer is removed after a day.
            ->whereNotNull('message_id')
            ->whereHas('conversation', fn ($query) => $query->where('reservation_id', $claim->reservation_id))
            ->first();

        if ($row === null) {
            throw ValidationException::withMessages(['message_attachment_id' => 'Choose a photo or file from this booking\'s conversation.']);
        }

        if ($claim->evidence()->where('message_attachment_id', $row->getKey())->exists()) {
            throw ValidationException::withMessages(['message_attachment_id' => 'That file is already attached to this claim.']);
        }

        $evidence = ReservationFeeClaimEvidence::query()->create([
            'organization_id' => $claim->organization_id,
            'fee_claim_id' => $claim->getKey(),
            'source' => ReservationFeeClaimEvidence::SOURCE_THREAD,
            'message_attachment_id' => $row->getKey(),
            'kind' => $row->kind === MessageAttachment::KIND_IMAGE ? ReservationFeeClaimEvidence::KIND_IMAGE : ReservationFeeClaimEvidence::KIND_FILE,
            'name' => $row->name ?? ($row->kind === MessageAttachment::KIND_IMAGE ? 'Photo' : 'Attachment'),
            'mime_type' => $row->mime_type,
            'size_bytes' => $row->size_bytes,
            'added_by_id' => $user->getKey(),
        ]);

        $this->recordEvidence($claim, $evidence, 'added');

        return $evidence;
    }

    /**
     * A cleaner's photo or video from a turnover on this booking, as
     * evidence: pointed at, not copied, and read from where task media is
     * kept.
     *
     * @throws ValidationException
     */
    public function linkTaskMedia(ReservationFeeClaim $claim, TaskPhoto $media, User $user): ReservationFeeClaimEvidence
    {
        $this->assertRoom($claim);

        $onBooking = Task::query()->whereKey($media->task_id)->where('reservation_id', $claim->reservation_id)->exists();

        if (! $onBooking) {
            throw ValidationException::withMessages(['task_photo_id' => 'Choose a photo or video from a clean of this booking.']);
        }

        if ($claim->evidence()->where('task_photo_id', $media->getKey())->exists()) {
            throw ValidationException::withMessages(['task_photo_id' => 'That photo is already attached to this claim.']);
        }

        $isImage = ! $media->isVideo() && in_array((string) $media->mime_type, AttachmentTypes::IMAGE_MIMES, true);

        $evidence = ReservationFeeClaimEvidence::query()->create([
            'organization_id' => $claim->organization_id,
            'fee_claim_id' => $claim->getKey(),
            'source' => ReservationFeeClaimEvidence::SOURCE_TASK,
            'task_photo_id' => $media->getKey(),
            'kind' => $isImage ? ReservationFeeClaimEvidence::KIND_IMAGE : ReservationFeeClaimEvidence::KIND_FILE,
            'name' => $this->cleanName((string) ($media->caption ?: basename((string) $media->path))),
            'mime_type' => $media->mime_type,
            'size_bytes' => $media->size_bytes,
            'added_by_id' => $user->getKey(),
        ]);

        $this->recordEvidence($claim, $evidence, 'added');

        return $evidence;
    }

    /** Take a file off a claim; an upload's file goes with it, a thread's stays in the thread. */
    public function removeEvidence(ReservationFeeClaim $claim, ReservationFeeClaimEvidence $evidence): void
    {
        if ($evidence->source === ReservationFeeClaimEvidence::SOURCE_UPLOAD && $evidence->isStored()) {
            $disk = AttachmentStorage::disk();
            $disk->delete((string) $evidence->path);

            if ($evidence->thumbnail_path !== null) {
                $disk->delete($evidence->thumbnail_path);
            }
        }

        $evidence->delete();
        $this->recordEvidence($claim, $evidence, 'removed');
    }

    /**
     * Where to read a file from: a path on the attachments disk, or (for a
     * thread file the channel holds and storage could not keep) its bytes.
     *
     * A turnover's media is read from its own disk, named in `disk`.
     *
     * @return array{path: string|null, contents: string|null, mime: string, name: string, disk?: string}
     *
     * @throws AttachmentUnavailable
     */
    public function open(ReservationFeeClaimEvidence $evidence, bool $thumbnail = false): array
    {
        $name = (string) ($evidence->name ?? 'evidence');

        if ($evidence->source === ReservationFeeClaimEvidence::SOURCE_UPLOAD) {
            if (! $evidence->isStored() || ! AttachmentStorage::stillHas((string) $evidence->path)) {
                throw new AttachmentUnavailable(AttachmentStorage::LOST_IN_DEPLOY, gone: true);
            }

            $path = (string) $evidence->path;
            $mime = (string) ($evidence->mime_type ?? 'application/octet-stream');

            if ($thumbnail && ($small = $this->thumbnail($evidence)) !== null) {
                return ['path' => $small, 'contents' => null, 'mime' => 'image/jpeg', 'name' => $name];
            }

            return ['path' => $path, 'contents' => null, 'mime' => $mime, 'name' => $name];
        }

        if ($evidence->source === ReservationFeeClaimEvidence::SOURCE_TASK) {
            $media = $evidence->task_photo_id === null ? null : TaskPhoto::query()->find($evidence->task_photo_id);

            if ($media === null || ! Storage::disk($media->disk)->exists($media->path)) {
                throw new AttachmentUnavailable('This photo is no longer kept with the clean it came from.', gone: true);
            }

            return ['path' => (string) $media->path, 'contents' => null, 'mime' => (string) ($media->mime_type ?? 'application/octet-stream'), 'name' => $name, 'disk' => (string) $media->disk];
        }

        $row = $evidence->message_attachment_id === null ? null : MessageAttachment::query()->find($evidence->message_attachment_id);
        $conversation = $row === null ? null : Conversation::query()->find($row->conversation_id);

        if ($row === null || $conversation === null) {
            throw new AttachmentUnavailable('This file is no longer in the conversation it came from.', gone: true);
        }

        [$row, $contents] = $this->attachments->open($conversation, AttachmentEntry::fromRow($row));
        $mime = (string) ($row->mime_type ?? 'application/octet-stream');

        if ($contents !== null) {
            return ['path' => null, 'contents' => $contents, 'mime' => $mime, 'name' => $name];
        }

        if ($thumbnail && ($small = $this->attachments->thumbnail($row)) !== null) {
            return ['path' => $small, 'contents' => null, 'mime' => 'image/jpeg', 'name' => $name];
        }

        return ['path' => (string) $row->path, 'contents' => null, 'mime' => $mime, 'name' => $name];
    }

    /**
     * Photos and files in this booking's guest threads that could be
     * attached as evidence, newest first.
     *
     * @return Collection<int, MessageAttachment>
     */
    public function threadFiles(Reservation $reservation): Collection
    {
        return MessageAttachment::query()
            ->whereNotNull('message_id')
            ->whereHas('conversation', fn ($query) => $query->where('reservation_id', $reservation->getKey()))
            ->orderByDesc('created_at')
            ->limit(40)
            ->get();
    }

    /**
     * Per currency, what is pending, paid and waived. Never one figure across
     * currencies.
     *
     * @param  Collection<int, ReservationFeeClaim>  $claims
     * @return list<array{currency: string, pending: int, paid: int, waived: int}>
     */
    public function totals(Collection $claims): array
    {
        $totals = [];

        foreach ($claims as $claim) {
            $currency = (string) $claim->currency;
            $totals[$currency] ??= ['currency' => $currency, 'pending' => 0, 'paid' => 0, 'waived' => 0];
            $totals[$currency][$claim->status] += (int) $claim->amount;
        }

        ksort($totals);

        return array_values($totals);
    }

    private function currency(Reservation $reservation, ?string $currency): string
    {
        $allowed = $this->currenciesFor($reservation);
        $currency = strtoupper(trim((string) $currency));

        if ($currency === '') {
            return $allowed[0];
        }

        if (! in_array($currency, $allowed, true)) {
            throw ValidationException::withMessages(['currency' => sprintf(
                '%s is not one of your currencies. Use the booking\'s (%s) or add it under Settings > Currencies.',
                $currency,
                $allowed[0],
            )]);
        }

        return $currency;
    }

    private function assertRoom(ReservationFeeClaim $claim): void
    {
        if ($claim->evidence()->count() >= self::MAX_EVIDENCE) {
            throw ValidationException::withMessages(['file' => sprintf('A claim can carry up to %d photos and files. Remove one first.', self::MAX_EVIDENCE)]);
        }
    }

    private function recordEvidence(ReservationFeeClaim $claim, ReservationFeeClaimEvidence $evidence, string $verb): void
    {
        $this->audit->record(
            action: 'reservation.fee_claim.evidence_'.$verb,
            subject: $claim,
            newValues: $verb === 'added' ? ['evidence_id' => $evidence->getKey(), 'source' => $evidence->source, 'name' => $evidence->name] : null,
            oldValues: $verb === 'removed' ? ['evidence_id' => $evidence->getKey(), 'source' => $evidence->source, 'name' => $evidence->name] : null,
            context: ['reservation_id' => $claim->reservation_id],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(ReservationFeeClaim $claim): array
    {
        return [
            'kind' => $claim->kind,
            'description' => $claim->description,
            'amount' => (int) $claim->amount,
            'currency' => $claim->currency,
            'status' => $claim->status,
            'paid_at' => $claim->paid_at?->toIso8601String(),
            'waived_reason' => $claim->waived_reason,
            'notes' => $claim->notes,
        ];
    }

    /**
     * A small copy of an uploaded photo, made once and kept beside it. Null
     * when the photo is small enough to be its own, or cannot be read here.
     */
    private function thumbnail(ReservationFeeClaimEvidence $evidence): ?string
    {
        if ($evidence->kind !== ReservationFeeClaimEvidence::KIND_IMAGE || ! $evidence->isStored()
            || ($evidence->size_bytes !== null && $evidence->size_bytes < self::THUMBNAIL_FROM_BYTES)
            || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $disk = AttachmentStorage::disk();

        if ($evidence->thumbnail_path !== null && $disk->exists($evidence->thumbnail_path)) {
            return $evidence->thumbnail_path;
        }

        try {
            $source = @imagecreatefromstring((string) $disk->get((string) $evidence->path));

            if ($source === false) {
                return null;
            }

            $width = imagesx($source);
            $height = imagesy($source);
            $scale = min(1, self::THUMBNAIL_EDGE / max($width, $height, 1));
            $thumb = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, imagesx($thumb), imagesy($thumb), $width, $height);

            ob_start();
            imagejpeg($thumb, null, 80);
            $bytes = (string) ob_get_clean();
        } catch (Throwable) {
            return null;
        }

        $path = $evidence->path.'-thumb';

        if (! $disk->put($path, $bytes)) {
            return null;
        }

        $evidence->forceFill(['thumbnail_path' => $path])->save();

        return $path;
    }

    private function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));

        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }

        return mb_strlen($name) > 150 ? mb_substr($name, 0, 140).'.'.AttachmentTypes::extensionOf($name) : $name;
    }
}
