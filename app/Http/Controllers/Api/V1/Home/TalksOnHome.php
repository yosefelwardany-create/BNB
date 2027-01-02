<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Home;

use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Services\HomeAccess;
use App\Domain\Home\Services\HomeDays;
use App\Domain\Home\Services\HomePresenter;
use App\Domain\Home\Services\HomeScopes;
use App\Domain\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/** What both Home controllers share: who may be here, and how a reply looks. */
trait TalksOnHome
{
    /** The person, when Home is theirs to use. */
    private function person(): User
    {
        $user = $this->currentUser();

        abort_unless(app(HomeAccess::class)->allows($user), 403, 'Habitat Home is not available for your account.');

        return $user;
    }

    /** @param  Collection<int, HomeEntry>  $entries */
    private function spoken(Collection $entries, int $status = 201): JsonResponse
    {
        $user = $this->currentUser();
        $organization = $this->organization();
        $day = app(HomeDays::class)->current($user, $organization);

        return response()->json([
            'data' => app(HomePresenter::class)->entries($entries, $user, $organization),
            'meta' => [
                'day' => $day->date(),
                'focus' => app(HomeScopes::class)->restore($user, $day->focus)->focus(),
            ],
        ], $status);
    }
}
