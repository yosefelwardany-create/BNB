<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Home\Contracts\WriteTool;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Every change made from Home: shown first, confirmed by a person, then done
 * target by target, each with its own result.
 *
 * Confirming claims the change once. What was true at the preview is read
 * again for each target before it is touched: the permission, and the state.
 * Anything that moved on in between is left alone and says so.
 */
class HomeActions
{
    /** How long a preview may be confirmed. */
    public const MINUTES = 30;

    /** After this, a change that never finished is called what it is: not known. */
    private const STUCK_MINUTES = 5;

    public function __construct(
        private readonly HomeTools $tools,
        private readonly HomeDays $days,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenancy,
    ) {}

    // ------------------------------------------------------------------
    // Preview
    // ------------------------------------------------------------------

    /**
     * Work out what would change, and keep it. Nothing is changed.
     *
     * @return array{action: HomeAction, body: string|null}
     *
     * @throws ValidationException
     */
    public function preview(HomeContext $context, HomeDay $day, ToolCall $call, ?HomeAction $parent = null, bool $isUndo = false): array
    {
        $tool = $this->tools->write($call->tool);

        if (! $this->tools->allowed($tool, $context)) {
            throw ValidationException::withMessages(['tool' => 'Your role cannot do that. ('.$tool->describe().'.)']);
        }

        $draft = $tool->prepare($context, $this->tools->arguments($tool, $call->arguments));

        $action = DB::transaction(function () use ($context, $day, $call, $draft, $parent, $isUndo): HomeAction {
            $action = HomeAction::query()->create([
                'home_day_id' => $day->getKey(),
                'user_id' => $context->user->getKey(),
                'tool' => $call->tool,
                'arguments' => $draft->arguments,
                'title' => mb_substr($draft->title, 0, 255),
                'effect' => $draft->effect,
                'consequence' => $draft->consequence,
                'options' => [
                    'confirm_label' => $draft->confirmLabel,
                    'reason_prompt' => $draft->reasonPrompt,
                    'acknowledge' => $draft->acknowledge,
                    'message_preview' => $draft->messagePreview,
                ],
                'parent_id' => $parent?->getKey(),
                'is_undo' => $isUndo,
                'expires_at' => CarbonImmutable::now()->addMinutes(self::MINUTES),
            ]);

            foreach ($draft->targets as $position => $target) {
                $this->target($action, $target, $position);
            }

            return $action;
        });

        return ['action' => $action->load('targets'), 'body' => $draft->body];
    }

    private function target(HomeAction $action, TargetDraft $target, int $position): void
    {
        $action->targets()->create($target->attributes() + ['position' => $position]);
    }

    // ------------------------------------------------------------------
    // Confirm, cancel, retry
    // ------------------------------------------------------------------

    /**
     * Do it. Pressing twice, or in two tabs, does it once: the second press
     * finds it claimed and is shown the same result.
     *
     * @throws ValidationException
     */
    public function confirm(HomeAction $action, User $user, ?string $reason = null, bool $acknowledged = false): HomeAction
    {
        $claimed = DB::transaction(function () use ($action, $reason, $acknowledged): bool {
            $fresh = $this->lock($action);

            if ($fresh->status !== HomeAction::AWAITING) {
                return false;
            }

            if ($this->isOver($fresh)) {
                $fresh->forceFill(['status' => HomeAction::EXPIRED])->save();

                return false;
            }

            if (! $fresh->targets->contains('status', HomeActionTarget::READY)) {
                throw ValidationException::withMessages(['action' => 'There is nothing here to change.']);
            }

            $reason = trim((string) $reason);

            if (($fresh->options['reason_prompt'] ?? null) !== null && (mb_strlen($reason) < 3 || mb_strlen($reason) > 500)) {
                throw ValidationException::withMessages(['reason' => 'Give a reason, in 3 to 500 characters. It stays on record.']);
            }

            if (($fresh->options['acknowledge'] ?? null) !== null && ! $acknowledged) {
                throw ValidationException::withMessages(['acknowledged' => 'Tick the box first: '.$fresh->options['acknowledge']]);
            }

            $fresh->forceFill([
                'status' => HomeAction::RUNNING,
                'reason' => $reason === '' ? null : $reason,
                'confirmed_at' => now(),
            ])->save();
            $fresh->targets()->where('status', HomeActionTarget::READY)->update(['status' => HomeActionTarget::PENDING]);

            return true;
        });

        return $claimed ? $this->run($action->refresh(), $user) : $this->settle($action->refresh()->load('targets'));
    }

    public function cancel(HomeAction $action): HomeAction
    {
        DB::transaction(function () use ($action): void {
            $fresh = $this->lock($action);

            if ($fresh->status === HomeAction::AWAITING) {
                $fresh->forceFill(['status' => HomeAction::CANCELLED, 'finished_at' => now()])->save();
            }
        });

        return $action->refresh()->load('targets');
    }

    /**
     * Try again what failed, and only that. Something that went out and was
     * never confirmed is not a failure, and is never sent a second time.
     *
     * @throws ValidationException
     */
    public function retry(HomeAction $action, User $user): HomeAction
    {
        DB::transaction(function () use ($action): void {
            $fresh = $this->lock($action);

            if (! $this->canRetry($fresh)) {
                throw ValidationException::withMessages(['action' => 'There is nothing here to try again. Ask for it again to get a new preview.']);
            }

            $fresh->targets()->whereKey($this->retryable($fresh)->pluck('id')->values()->all())->update(['status' => HomeActionTarget::PENDING, 'reason' => null, 'result' => null]);
            $fresh->forceFill(['status' => HomeAction::RUNNING, 'finished_at' => null])->save();
        });

        return $this->run($action->refresh(), $user);
    }

    // ------------------------------------------------------------------
    // What else can be done with it
    // ------------------------------------------------------------------

    public function canConfirm(HomeAction $action): bool
    {
        return $action->status === HomeAction::AWAITING && ! $this->isOver($action)
            && $action->targets->contains('status', HomeActionTarget::READY);
    }

    public function canRetry(HomeAction $action): bool
    {
        return in_array($action->status, [HomeAction::PARTIAL, HomeAction::FAILED], true)
            && $this->isOfToday($action) && $this->retryable($action)->isNotEmpty();
    }

    /** What would set it back, when something truly would and nobody did yet. */
    public function undoing(HomeAction $action): ?ToolCall
    {
        if (! in_array($action->status, [HomeAction::SUCCEEDED, HomeAction::PARTIAL], true) || $action->is_undo) {
            return null;
        }

        $undone = HomeAction::query()->where('parent_id', $action->getKey())->where('is_undo', true)
            ->whereIn('status', [HomeAction::RUNNING, HomeAction::SUCCEEDED, HomeAction::PARTIAL])->exists();

        return $undone ? null : $this->tools->write($action->tool)->undo($action);
    }

    public function undoNote(HomeAction $action): ?string
    {
        return in_array($action->status, [HomeAction::SUCCEEDED, HomeAction::PARTIAL, HomeAction::UNCONFIRMED], true)
            ? $this->tools->write($action->tool)->undoNote($action)
            : null;
    }

    /** Whether the decision is a rule that could hold at other properties too. */
    public function isReusable(HomeAction $action): bool
    {
        return in_array($action->status, [HomeAction::SUCCEEDED, HomeAction::PARTIAL], true)
            && ! $action->is_undo
            && array_key_exists('value', $action->arguments)
            && $this->tools->write($action->tool)->isReusable();
    }

    /**
     * Blocks that show the state after it ran.
     *
     * @return list<array<string, mixed>>
     */
    public function after(HomeAction $action): array
    {
        $ran = $action->targets->contains(fn (HomeActionTarget $target): bool => in_array($target->status, [HomeActionTarget::SUCCEEDED, HomeActionTarget::UNCONFIRMED], true));

        return $ran ? $this->tools->write($action->tool)->after($action) : [];
    }

    /**
     * Close what time has closed: a preview nobody confirmed, and a run whose
     * process died half way. What was started and never reported back is not
     * known, and is never called done or failed.
     */
    public function settle(HomeAction $action): HomeAction
    {
        if ($action->status === HomeAction::AWAITING && $this->isOver($action)) {
            HomeAction::query()->whereKey($action->getKey())->where('status', HomeAction::AWAITING)->update(['status' => HomeAction::EXPIRED]);
            $action->refresh()->load('targets');
        }

        if ($action->status === HomeAction::RUNNING && $action->updated_at->lessThan(now()->subMinutes(self::STUCK_MINUTES))) {
            DB::transaction(function () use ($action): void {
                $fresh = $this->lock($action);

                if ($fresh->status !== HomeAction::RUNNING) {
                    return;
                }

                foreach ($fresh->targets->where('status', HomeActionTarget::PENDING) as $target) {
                    $this->keep($target, $target->attempts > 0
                        ? TargetOutcome::unconfirmed('It was started and never reported back, so whether it happened is not known. Check before doing it again.')
                        : TargetOutcome::failed('It was never started.'));
                }

                $this->finish($fresh);
            });
            $action->refresh()->load('targets');
        }

        return $action;
    }

    // ------------------------------------------------------------------

    private function run(HomeAction $action, User $user): HomeAction
    {
        $action->load(['targets', 'user']);
        $tool = $this->tools->write($action->tool);

        foreach ($action->targets->where('status', HomeActionTarget::PENDING) as $target) {
            // Kept before the work, so a run that dies here can be told apart
            // from one that never began.
            $target->forceFill(['attempts' => $target->attempts + 1])->save();

            $outcome = $this->one($tool, $action, $target, $user);
            $this->keep($target, $outcome);
            $this->record($action, $target, $user);
            $action->touch();
        }

        $this->finish($action);

        return $action->refresh()->load('targets');
    }

    private function one(WriteTool $tool, HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        try {
            if (! $this->still($tool, $action, $target, $user)) {
                return TargetOutcome::failed('Your access changed since the preview, so this was left as it was.', again: false);
            }

            if ($target->before !== null && array_key_exists('value', $target->before)) {
                $now = $tool->current($target, $action);

                if ($now !== $target->before['value']) {
                    return $now === ($target->after['value'] ?? null)
                        ? TargetOutcome::already('It was already set so by the time you confirmed.')
                        : TargetOutcome::failed('It changed since the preview, so it was left as it is. Ask again to see it as it is now.', again: false);
                }
            }

            return $tool->run($action, $target, $user);
        } catch (ValidationException $e) {
            return TargetOutcome::failed($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $action->consequence === HomeAction::CHANNEL || $action->consequence === HomeAction::GUEST_MESSAGE
                ? TargetOutcome::unconfirmed('It stopped half way, so whether it arrived is not known. Check before doing it again.')
                : TargetOutcome::failed('Something went wrong, and nothing was confirmed. You can try again.');
        }
    }

    /** The permissions and the property, as they are now. */
    private function still(WriteTool $tool, HomeAction $action, HomeActionTarget $target, User $user): bool
    {
        foreach ($tool->permissions() as $permission) {
            if (! $this->access->allowsAny($user, explode('|', $permission), $action->organization_id)) {
                return false;
            }
        }

        $visible = $this->access->restrictedPropertyIds($user, $action->organization_id);

        // A conversation on no property is open to whoever reads the inbox;
        // its tool asks the conversation's own rule.
        return $target->property_id === null
            ? $visible === null || $target->record_type === HomeRecord::CONVERSATION
            : Property::query()->visibleTo($visible)->whereKey($target->property_id)->exists();
    }

    private function keep(HomeActionTarget $target, TargetOutcome $outcome): void
    {
        $target->forceFill(['status' => $outcome->status, 'reason' => $outcome->reason, 'result' => $outcome->result])->save();
    }

    private function finish(HomeAction $action): void
    {
        $statuses = $action->targets()->whereIn('status', [HomeActionTarget::SUCCEEDED, HomeActionTarget::FAILED, HomeActionTarget::UNCONFIRMED])->pluck('status');
        $failed = $statuses->contains(HomeActionTarget::FAILED);

        $action->forceFill([
            'status' => match (true) {
                $failed && $statuses->unique()->count() > 1 => HomeAction::PARTIAL,
                $failed => HomeAction::FAILED,
                $statuses->contains(HomeActionTarget::UNCONFIRMED) => HomeAction::UNCONFIRMED,
                default => HomeAction::SUCCEEDED,
            },
            'finished_at' => now(),
        ])->save();
    }

    private function record(HomeAction $action, HomeActionTarget $target, User $user): void
    {
        $this->audit->record(
            action: 'home.'.$action->tool,
            subject: $target->property_id === null ? null : Property::query()->find($target->property_id),
            oldValues: $target->before === null ? null : ['value' => $target->before['label'] ?? $target->before['value'] ?? null],
            newValues: $target->after === null ? null : ['value' => $target->after['label'] ?? $target->after['value'] ?? null],
            description: mb_substr(sprintf('%s, from Home: %s%s (%s)', $user->fullName(), $action->title, $target->record_label === null ? '' : ', '.$target->record_label, $target->status), 0, 500),
            context: ['home_action_id' => $action->getKey(), 'status' => $target->status],
            organizationId: $action->organization_id,
        );
    }

    /** @return Collection<int, HomeActionTarget> */
    private function retryable(HomeAction $action): Collection
    {
        return $action->targets->filter(fn (HomeActionTarget $target): bool => $target->status === HomeActionTarget::FAILED && ($target->result['again'] ?? true) !== false);
    }

    private function lock(HomeAction $action): HomeAction
    {
        return HomeAction::query()->with(['targets', 'day'])->whereKey($action->getKey())->lockForUpdate()->firstOrFail();
    }

    /** Past its half hour, or from a day that is over: neither may be confirmed. */
    private function isOver(HomeAction $action): bool
    {
        return $action->expires_at->isPast() || ! $this->isOfToday($action);
    }

    public function isOfToday(HomeAction $action): bool
    {
        $action->loadMissing('day');

        return $this->days->isToday($action->day, $this->tenancy->organizationOrFail());
    }
}
