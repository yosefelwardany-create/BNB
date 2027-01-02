<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\PhotoChecks\PhotoChecks;
use App\Domain\Users\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A manager passes a clean by hand. The reason is asked for and kept, exactly
 * as on the photo check's own page.
 */
class ApprovePhotoCheckTool extends Changes
{
    public function __construct(private readonly PhotoChecks $checks) {}

    public static function key(): string
    {
        return 'approve_photo_check';
    }

    public function describe(): string
    {
        return 'Approve a photo check by hand, with a reason';
    }

    public function permissions(): array
    {
        return ['inspections.manage'];
    }

    public function arguments(): array
    {
        return ['photo_check_id' => ['sometimes', 'string', 'max:26']];
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $id = $arguments['photo_check_id'] ?? $context->record(HomeRecord::PHOTO_CHECK)?->id;
        $check = $id === null ? null : PhotoCheck::query()->with(['property', 'task'])->whereIn('property_id', $context->ids())->find($id);

        if ($check === null) {
            $this->refuse('Ask why the apartment is unchecked first, so the photos are in front of you when you approve it.');
        }

        $name = $check->property->displayName();
        $ready = $check->isOpen() && ! $check->isCheckout();

        return new ActionDraft(
            title: 'Approve the photo check at '.$name.' by hand',
            effect: "Passes this clean at {$name} without the photos matching, and finishes its cleaning task. Your name and your reason stay on record.",
            consequence: HomeAction::RECORD,
            targets: [new TargetDraft(
                $check->property,
                $ready ? HomeActionTarget::READY : ($check->isOpen() ? HomeActionTarget::INELIGIBLE : HomeActionTarget::ALREADY),
                $this->state($check->status, 'Not checked'),
                $this->state(PhotoCheck::APPROVED, 'Approved by you'),
                match (true) {
                    ! $check->isOpen() => 'This photo check is finished.',
                    $check->isCheckout() => 'A checkout check records how the apartment was left. There is nothing to approve.',
                    default => null,
                },
                HomeRecord::PHOTO_CHECK,
                (string) $check->getKey(),
                'Photo check at '.$name,
            )],
            confirmLabel: 'Approve by hand',
            arguments: ['photo_check_id' => $check->getKey()],
            reasonPrompt: $ready ? 'Why is it fine as it is?' : null,
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return PhotoCheck::query()->whereKey($target->record_id)->value('status');
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $check = PhotoCheck::query()->with('task')->where('property_id', $target->property_id)->findOrFail($target->record_id);

        try {
            $check = $this->checks->approve($check, $user, trim((string) $action->reason));
        } catch (ValidationException $e) {
            return TargetOutcome::failed($e->getMessage(), again: false);
        }

        return $check->status === PhotoCheck::APPROVED
            ? TargetOutcome::done('Approved by '.$user->fullName().'.')
            : TargetOutcome::failed('It was sent, and the check does not read as approved. Open it to see.');
    }

    public function undoNote(HomeAction $action): ?string
    {
        return 'An approval stays on record. To look again, start a new photo check.';
    }
}
