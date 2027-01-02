<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Home;

use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Services\HomeBrief;
use App\Domain\Home\Services\HomeConversation;
use App\Domain\Home\Services\HomeDays;
use App\Domain\Home\Services\HomePresenter;
use App\Domain\Home\Services\HomeRoom;
use App\Domain\Home\Services\HomeScopes;
use App\Domain\Users\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The room, the day, and what is said in it. */
class HomeController extends Controller
{
    use TalksOnHome;

    public function __construct(
        private readonly HomeDays $days,
        private readonly HomeScopes $scopes,
        private readonly HomeConversation $conversation,
        private readonly HomePresenter $presenter,
    ) {}

    public function room(HomeRoom $room): JsonResponse
    {
        $user = $this->person();
        $last = HomeDay::query()->where('user_id', $user->getKey())->whereNotNull('last_seen_at')->orderByDesc('day')->first();

        return response()->json(['data' => $room->for($this->everything($user), $last)]);
    }

    /** The person has seen the room: what comes next is measured from here. */
    public function visit(HomeAttention $attention): JsonResponse
    {
        $user = $this->person();
        $this->days->current($user, $this->organization())->forceFill([
            'last_seen_at' => now(),
            'seen' => HomeBrief::snapshot($attention->for($this->everything($user))),
        ])->save();

        return response()->json(['data' => ['seen_at' => now()->toIso8601String()]]);
    }

    public function today(): JsonResponse
    {
        $user = $this->person();
        $organization = $this->organization();

        return response()->json(['data' => $this->presenter->day($this->days->current($user, $organization), $user, $organization)]);
    }

    public function days(): JsonResponse
    {
        return response()->json(['data' => $this->days->list($this->person())]);
    }

    public function day(string $date): JsonResponse
    {
        $user = $this->person();
        $organization = $this->organization();
        $day = $date === $this->days->today($organization)->toDateString()
            ? $this->days->current($user, $organization)
            : $this->days->find($user, $date);

        abort_if($day === null, 404, 'Nothing was said here on that day.');

        return response()->json(['data' => $this->presenter->day($day, $user, $organization)]);
    }

    public function focus(Request $request): JsonResponse
    {
        $user = $this->person();
        $scope = $this->scopeOf($user, $request);
        $this->days->focus($this->days->current($user, $this->organization()), $scope);

        return response()->json(['data' => $scope->focus()]);
    }

    public function draft(Request $request): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate([
            'scope_key' => ['required', 'string', 'regex:/^(?:habitat|group|agent:[0-9a-zA-Z]{26})$/'],
            'body' => ['present', 'nullable', 'string', 'max:4000'],
        ]);
        $draft = $this->days->draft($user, $this->organization(), $data['scope_key'], (string) $data['body']);

        return response()->json(['data' => [
            'scope_key' => $draft->scope_key,
            'body' => $draft->body,
            'updated_at' => $draft->updated_at->toIso8601String(),
        ]]);
    }

    public function say(Request $request): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'client_key' => ['required', 'string', 'min:8', 'max:64'],
        ]);

        return $this->spoken($this->conversation->say($user, $this->organization(), $this->scopeOf($user, $request), trim($data['body']), $data['client_key']));
    }

    public function open(Request $request): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate(['attention_key' => ['required', 'string', 'max:80']]);

        return $this->spoken($this->conversation->open($user, $this->organization(), $data['attention_key']));
    }

    public function carry(Request $request): JsonResponse
    {
        $user = $this->person();
        $data = $request->validate(['entry_id' => ['required', 'string', 'max:26']]);
        $entry = HomeEntry::query()->where('user_id', $user->getKey())->findOrFail($data['entry_id']);

        return $this->spoken($this->conversation->carry($user, $this->organization(), $entry));
    }

    private function everything(User $user): HomeContext
    {
        return $this->conversation->context($user, $this->organization(), $this->scopes->make($user, HomeScope::HABITAT));
    }

    /** Who it is for, each property checked against what the person may see now. */
    private function scopeOf(User $user, Request $request): HomeScope
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(HomeScope::MODES)],
            'property_ids' => ['present', 'array', 'max:'.HomeScopes::MAX],
            'property_ids.*' => ['string', 'max:26'],
            'record' => ['sometimes', 'nullable', 'array'],
            'record.type' => ['required_with:record', 'string', 'max:40'],
            'record.id' => ['required_with:record', 'string', 'max:40'],
        ]);

        return $this->scopes->make($user, $data['mode'], $data['property_ids'], $data['record'] ?? null);
    }
}
