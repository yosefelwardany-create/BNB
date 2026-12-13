<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Users\Services\Changelog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "What's New": the releases in config/changelog.php meant for the person
 * signed in, and putting them away once read.
 *
 * Outside the tenant middleware, like auth/me: it is about a person, and a
 * platform owner with no account selected still has news to read. When an
 * account is selected, it decides the person's role and so what they see.
 *
 * Internal releases never appear in any answer here.
 */
class ChangelogController extends Controller
{
    public function __construct(private readonly Changelog $changelog) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->state());
    }

    public function seen(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'release_id' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $user = $this->currentUser();

        if (! $this->changelog->markSeen($user, $this->organizationOrNull(), $validated['release_id'] ?? null)) {
            throw ValidationException::withMessages([
                'release_id' => 'There is no such release for you to put away.',
            ]);
        }

        return response()->json([
            'ok' => true,
            'last_seen_changelog_id' => $user->last_seen_changelog_id,
            ...$this->state(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $user = $this->currentUser();
        $organization = $this->organizationOrNull();

        $releases = $this->changelog->visibleTo($user, $organization);
        $unseen = $this->changelog->unseenBy($user, $organization, $releases);

        return [
            'releases' => $releases,
            'latest_id' => $releases[0]['id'] ?? null,
            'last_seen_id' => $user->last_seen_changelog_id,
            'has_unseen' => $unseen !== [],
            'unseen_releases' => $unseen,
        ];
    }
}
