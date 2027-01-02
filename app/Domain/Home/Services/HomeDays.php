<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Models\HomeDraft;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The days of somebody's conversation.
 *
 * The server alone decides what today is, in the workspace's timezone, and a
 * message always lands on today whatever the browser believes. Two tabs, two
 * devices or a refresh at midnight find the same day: the unique key decides,
 * not the order the requests arrive in.
 */
class HomeDays
{
    /** How far back the date picker goes. */
    public const LISTED = 120;

    public function today(Organization $organization): CarbonImmutable
    {
        return CarbonImmutable::now($this->zone($organization))->startOfDay();
    }

    public function zone(Organization $organization): string
    {
        return in_array($organization->timezone, timezone_identifiers_list(), true) ? $organization->timezone : 'UTC';
    }

    /** Today's day, made the first time it is needed. */
    public function current(User $user, Organization $organization): HomeDay
    {
        $today = $this->today($organization);
        $find = fn (): ?HomeDay => $this->find($user, $today->toDateString());

        $day = $find();

        if ($day === null) {
            // The focus carries over midnight: changing days should not move
            // somebody away from the agent they were talking to.
            $last = HomeDay::query()->where('user_id', $user->getKey())->orderByDesc('day')->first();

            DB::table('home_days')->insertOrIgnore([
                'id' => strtolower((string) Str::ulid()),
                'organization_id' => $organization->getKey(),
                'user_id' => $user->getKey(),
                'day' => $today->toDateString(),
                'timezone' => $this->zone($organization),
                'focus' => $last?->focus === null ? null : json_encode(['record' => null] + $last->focus),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $day = $find();
        }

        return $day;
    }

    /** A day that exists, this person's own. Never makes one. */
    public function find(User $user, string $date): ?HomeDay
    {
        [$year, $month, $number] = array_map(intval(...), explode('-', $date));

        if (! checkdate($month, $number, $year)) {
            return null;
        }

        return HomeDay::query()->where('user_id', $user->getKey())->whereDate('day', $date)->first();
    }

    public function isToday(HomeDay $day, Organization $organization): bool
    {
        return $day->date() === $this->today($organization)->toDateString();
    }

    /**
     * The days there is something to read on, newest first.
     *
     * @return list<array{date: string, messages: int, decisions: int}>
     */
    public function list(User $user): array
    {
        return HomeDay::query()
            ->where('user_id', $user->getKey())
            ->whereHas('entries')
            ->withCount(['entries as messages' => fn ($query) => $query->where('role', HomeEntry::OPERATOR)])
            ->addSelect(['decisions' => HomeAction::query()
                ->selectRaw('count(*)')
                ->whereColumn('home_actions.home_day_id', 'home_days.id')
                ->whereNotNull('confirmed_at')])
            ->orderByDesc('day')
            ->limit(self::LISTED)
            ->get()
            ->map(fn (HomeDay $day): array => [
                'date' => $day->date(),
                'messages' => (int) $day->getAttribute('messages'),
                'decisions' => (int) $day->getAttribute('decisions'),
            ])
            ->all();
    }

    public function focus(HomeDay $day, HomeScope $scope): HomeDay
    {
        $day->forceFill(['focus' => $scope->focus()])->save();

        return $day;
    }

    public function draft(User $user, Organization $organization, string $key, string $body): HomeDraft
    {
        $now = now();

        DB::table('home_drafts')->upsert([[
            'id' => strtolower((string) Str::ulid()),
            'organization_id' => $organization->getKey(),
            'user_id' => $user->getKey(),
            'scope_key' => $key,
            'body' => $body,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['organization_id', 'user_id', 'scope_key'], ['body', 'updated_at']);

        return HomeDraft::query()->where('user_id', $user->getKey())->where('scope_key', $key)->firstOrFail();
    }

    /** @return array<string, array{body: string, updated_at: string}> */
    public function drafts(User $user): array
    {
        return HomeDraft::query()
            ->where('user_id', $user->getKey())
            ->where('body', '!=', '')
            ->get()
            ->mapWithKeys(fn (HomeDraft $draft): array => [$draft->scope_key => [
                'body' => $draft->body,
                'updated_at' => $draft->updated_at->toIso8601String(),
            ]])
            ->all();
    }

    public static function draftKey(HomeScope $scope): string
    {
        $agent = $scope->agent();

        return $agent === null ? $scope->mode : 'agent:'.$agent->getKey();
    }
}
