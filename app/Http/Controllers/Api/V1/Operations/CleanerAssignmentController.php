<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Operations\Services\CleanerAssignments;
use App\Domain\Properties\Enums\PropertyStatus;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Who cleans where: each property's primary cleaner and backups, and the
 * cleaner-only access notes, from one panel; and the button that gives every
 * unassigned upcoming turnover its property's cleaner.
 *
 * A host limited to some properties sees and changes only those.
 */
class CleanerAssignmentController extends Controller
{
    public function __construct(
        private readonly CleanerAssignments $assignments,
        private readonly AccessControl $access,
    ) {}

    public function index(): JsonResponse
    {
        $properties = Property::query()
            ->visibleTo($this->access->restrictedPropertyIds($this->currentUser()))
            ->where('status', '!=', PropertyStatus::Archived->value)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $this->assignments->describe($properties)]);
    }

    public function update(Request $request, Property $property): JsonResponse
    {
        $this->ensureVisible($property);

        $data = $request->validate([
            'primary_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'backup_ids' => ['sometimes', 'array', 'max:20'],
            'backup_ids.*' => ['string', 'max:40', 'distinct'],
            // How a cleaner gets in. Read only by the cleaners of the
            // property's turnovers; never sent to a guest.
            'cleaner_access_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if (array_key_exists('primary_id', $data) || array_key_exists('backup_ids', $data)) {
            $current = $this->assignments->describe(collect([$property]))[0];

            $primary = array_key_exists('primary_id', $data) ? $data['primary_id'] : ($current['primary']['id'] ?? null);
            $backups = array_key_exists('backup_ids', $data)
                ? array_values($data['backup_ids'])
                : array_column($current['backups'], 'id');
            $backups = array_values(array_diff($backups, [$primary]));

            $this->ensureMembers(array_values(array_filter([$primary, ...$backups])));
            $this->assignments->replace($property, $primary, $backups, $this->currentUser());
        }

        if (array_key_exists('cleaner_access_notes', $data)) {
            $notes = $data['cleaner_access_notes'];
            $property->forceFill(['cleaner_access_notes' => $notes === null || trim($notes) === '' ? null : trim($notes)])->save();
        }

        return response()->json([
            'message' => 'Saved.',
            'data' => $this->assignments->describe(collect([$property->fresh()]))[0],
        ]);
    }

    /**
     * Give every open, unassigned, upcoming turnover its property's cleaner.
     * Safe to press twice: the second press finds nothing left to do.
     */
    public function assignUnassigned(): JsonResponse
    {
        $result = $this->assignments->assignUnassigned($this->access->restrictedPropertyIds($this->currentUser()));

        return response()->json([
            'message' => match (true) {
                $result['assigned'] === 0 && $result['unassigned'] === 0 => 'Every upcoming turnover already has a cleaner.',
                $result['unassigned'] === 0 => sprintf('Assigned %d %s.', $result['assigned'], $result['assigned'] === 1 ? 'turnover' : 'turnovers'),
                default => sprintf(
                    'Assigned %d %s. %d still %s a cleaner: set a primary or a backup for %s.',
                    $result['assigned'],
                    $result['assigned'] === 1 ? 'turnover' : 'turnovers',
                    $result['unassigned'],
                    $result['unassigned'] === 1 ? 'needs' : 'need',
                    $result['unassigned'] === 1 ? 'its property' : 'their properties',
                ),
            },
            'data' => $result,
        ]);
    }

    // ------------------------------------------------------------------

    private function ensureVisible(Property $property): void
    {
        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        abort_unless($allowed === null || in_array($property->getKey(), $allowed, true), 404);
    }

    /**
     * @param  list<string>  $userIds
     */
    private function ensureMembers(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        $known = Membership::query()->whereIn('user_id', $userIds)->distinct()->count('user_id');

        if ($known !== count(array_unique($userIds))) {
            throw ValidationException::withMessages([
                'primary_id' => __('Choose from the people on your team.'),
            ]);
        }
    }
}
