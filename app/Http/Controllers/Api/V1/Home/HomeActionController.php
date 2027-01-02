<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Home;

use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Services\HomeActions;
use App\Domain\Home\Services\HomeConversation;
use App\Domain\Home\Services\HomePresenter;
use App\Domain\Home\Services\HomeScopes;
use App\Domain\Users\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Changes asked for on Home. `prepare`, `undo` and `elsewhere` make a
 * preview; `confirm` and `retry` are the only two that change anything.
 */
class HomeActionController extends Controller
{
    use TalksOnHome;

    public function __construct(
        private readonly HomeActions $actions,
        private readonly HomeConversation $conversation,
        private readonly HomeScopes $scopes,
        private readonly HomePresenter $presenter,
    ) {}

    public function prepare(Request $request): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate([
            'tool' => ['required', 'string', 'max:40'],
            'arguments' => ['present', 'array'],
            'property_ids' => ['present', 'array', 'max:'.HomeScopes::MAX],
            'property_ids.*' => ['string', 'max:26'],
            'client_key' => ['required', 'string', 'min:8', 'max:64'],
        ]);
        $scope = $data['property_ids'] === []
            ? $this->scopes->make($user, HomeScope::HABITAT)
            : $this->scopes->make($user, HomeScope::GROUP, $data['property_ids']);

        return $this->spoken($this->conversation->prepare($user, $this->organization(), new ToolCall($data['tool'], $data['arguments']), $scope, $data['client_key']));
    }

    public function confirm(Request $request, string $action): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'acknowledged' => ['sometimes', 'boolean'],
        ]);

        return $this->settled($user, $this->actions->confirm($this->mine($user, $action), $user, $data['reason'] ?? null, (bool) ($data['acknowledged'] ?? false)));
    }

    public function cancel(string $action): JsonResponse
    {
        $user = $this->person();

        return $this->settled($user, $this->actions->cancel($this->mine($user, $action)));
    }

    public function retry(string $action): JsonResponse
    {
        $user = $this->person();

        return $this->settled($user, $this->actions->retry($this->mine($user, $action), $user));
    }

    public function undo(string $action): JsonResponse
    {
        $user = $this->person();
        $habitat = $this->conversation->context($user, $this->organization(), $this->scopes->make($user, HomeScope::HABITAT));

        return $this->spoken(collect([$this->conversation->undo($this->mine($user, $action), $habitat)]));
    }

    public function elsewhere(Request $request, string $action): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate([
            'property_ids' => ['required', 'array', 'min:1', 'max:'.HomeScopes::MAX],
            'property_ids.*' => ['string', 'max:26'],
        ]);
        $scope = $this->scopes->make($user, HomeScope::GROUP, $data['property_ids']);
        $context = $this->conversation->context($user, $this->organization(), $scope);

        return $this->spoken(collect([$this->conversation->elsewhere($this->mine($user, $action), $context, $scope->properties)]));
    }

    /** Somebody's own change, in this account; anybody else's does not exist. */
    private function mine(User $user, string $id): HomeAction
    {
        return HomeAction::query()->with(['targets', 'day'])->where('user_id', $user->getKey())->findOrFail($id);
    }

    private function settled(User $user, HomeAction $action): JsonResponse
    {
        return response()->json(['data' => $this->presenter->entries(collect([$this->conversation->settled($action)]), $user, $this->organization())[0]]);
    }
}
