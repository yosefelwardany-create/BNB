<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\CleanerPortal\CleanerTurnoverPresenter;
use App\Domain\Operations\Models\TaskPhoto;
use App\Domain\Operations\Models\TurnoverReport;
use App\Domain\Operations\Models\TurnoverSupplyFlag;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What cleaners flagged from the portal, for whoever runs the day: low
 * supplies to restock (and mark resolved), and the reports they sent. Within
 * the properties the caller may see.
 */
class TurnoverFlagController extends Controller
{
    private const USER_COLUMNS = ['id', 'first_name', 'last_name'];

    public function __construct(
        private readonly AccessControl $access,
        private readonly CleanerTurnoverPresenter $presenter,
    ) {}

    public function supplyFlags(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'nullable', 'in:open,resolved,all'],
            'property_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'task_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        $status = $data['status'] ?? 'open';

        $flags = $this->scoped(TurnoverSupplyFlag::query())
            ->when($status === 'open', fn (Builder $query) => $query->whereNull('resolved_at'))
            ->when($status === 'resolved', fn (Builder $query) => $query->whereNotNull('resolved_at'))
            ->when($data['property_id'] ?? null, fn (Builder $query, string $id) => $query->where('property_id', $id))
            ->when($data['task_id'] ?? null, fn (Builder $query, string $id) => $query->where('task_id', $id))
            ->with([
                'property:id,name',
                'flaggedBy:'.implode(',', self::USER_COLUMNS),
                'resolvedBy:'.implode(',', self::USER_COLUMNS),
                'media',
            ])
            ->latest()
            ->limit(200)
            ->get();

        return response()->json(['data' => $flags->map(fn (TurnoverSupplyFlag $flag): array => $this->flag($flag))->values()->all()]);
    }

    public function resolve(string $flag): JsonResponse
    {
        $found = $this->scoped(TurnoverSupplyFlag::query())->whereKey($flag)->first();
        abort_if($found === null, 404, 'That supply flag is not one you can see.');

        if ($found->isOpen()) {
            $found->forceFill(['resolved_at' => now(), 'resolved_by_id' => $this->currentUser()->getKey()])->save();
        }

        $found->load([
            'property:id,name',
            'flaggedBy:'.implode(',', self::USER_COLUMNS),
            'resolvedBy:'.implode(',', self::USER_COLUMNS),
            'media',
        ]);

        return response()->json(['data' => $this->flag($found)]);
    }

    public function reports(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'task_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'kind' => ['sometimes', 'nullable', 'in:'.implode(',', TurnoverReport::KINDS)],
        ]);

        $reports = $this->scoped(TurnoverReport::query())
            ->when($data['property_id'] ?? null, fn (Builder $query, string $id) => $query->where('property_id', $id))
            ->when($data['task_id'] ?? null, fn (Builder $query, string $id) => $query->where('task_id', $id))
            ->when($data['kind'] ?? null, fn (Builder $query, string $kind) => $query->where('kind', $kind))
            ->with(['property:id,name', 'reportedBy:'.implode(',', self::USER_COLUMNS), 'media'])
            ->latest()
            ->limit(200)
            ->get();

        return response()->json(['data' => $reports->map(fn (TurnoverReport $report): array => [
            ...$this->presenter->report($report, null, false),
            'task_id' => (string) $report->task_id,
            'property' => $report->property === null ? null : ['id' => (string) $report->property->getKey(), 'name' => $report->property->name],
            'reported_by' => $this->person($report->reportedBy),
        ])->values()->all()]);
    }

    /**
     * @template TModel of TurnoverSupplyFlag|TurnoverReport
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function scoped(Builder $query): Builder
    {
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        return $query->when($restricted !== null, fn (Builder $inner) => $inner->whereIn('property_id', $restricted ?? []));
    }

    /** @return array<string, mixed> */
    private function flag(TurnoverSupplyFlag $flag): array
    {
        return [
            ...$this->presenter->supplyFlag($flag, null, false),
            'task_id' => (string) $flag->task_id,
            'property' => $flag->property === null ? null : ['id' => (string) $flag->property->getKey(), 'name' => $flag->property->name],
            'flagged_by' => $this->person($flag->flaggedBy),
            'resolved_by' => $this->person($flag->resolvedBy),
            'media' => $flag->media->map(fn (TaskPhoto $photo): array => $this->presenter->media($photo, null, false))->values()->all(),
        ];
    }

    /** @return array{id: string, name: string}|null */
    private function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => (string) $user->getKey(), 'name' => $user->fullName()];
    }
}
