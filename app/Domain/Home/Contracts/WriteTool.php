<?php

declare(strict_types=1);

namespace App\Domain\Home\Contracts;

use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Users\Models\User;

/**
 * Changes something, in two steps that never touch: `prepare` only looks, and
 * `run` is called once per target after a person confirmed.
 */
interface WriteTool extends HomeTool
{
    /** @param  array<string, mixed>  $arguments */
    public function prepare(HomeContext $context, array $arguments): ActionDraft;

    /**
     * What the target is now, in the form its `before` was kept, so a target
     * that moved on since the preview is left alone. Null when there is
     * nothing to compare, which a tool must have a reason for.
     */
    public function current(HomeActionTarget $target, HomeAction $action): mixed;

    /**
     * Do it for one target, through the service its own screen uses, as this
     * person. The caller has read the permission and the state again already;
     * a record's own policy is checked here.
     */
    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome;

    /** A rule that makes sense for other properties too, not a one-off about one record. */
    public function isReusable(): bool;

    /**
     * What would set back what this action changed, or null when nothing
     * truly can. It is previewed and confirmed like any other change.
     */
    public function undo(HomeAction $action): ?ToolCall;

    /** Why there is no undo, or what an undo would not take back. */
    public function undoNote(HomeAction $action): ?string;

    /**
     * What to show once it ran: the resulting state, and its controls.
     *
     * @return list<array<string, mixed>>
     */
    public function after(HomeAction $action): array;
}
