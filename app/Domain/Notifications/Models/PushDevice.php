<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Models;

use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\PersonalAccessToken;

/** A phone with the supervisor app, signed in and allowed to show alerts. */
class PushDevice extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'user_id', 'personal_access_token_id', 'token', 'platform'];

    protected $hidden = ['token'];

    /** Add a phone, or move it to whoever is signed in on it now. */
    public static function register(User $user, string $organizationId, PersonalAccessToken $signIn, string $token, string $platform): void
    {
        self::query()->withoutGlobalScopes()->upsert(
            [[
                'organization_id' => $organizationId,
                'user_id' => $user->getKey(),
                'personal_access_token_id' => $signIn->getKey(),
                'token' => $token,
                'platform' => $platform,
            ]],
            ['token'],
            ['organization_id', 'user_id', 'personal_access_token_id', 'platform'],
        );
    }

    /** Phones whose sign-in still works. */
    public function scopeSignedIn(Builder $query): Builder
    {
        return $query->whereIn('personal_access_token_id', PersonalAccessToken::query()
            ->where(fn (Builder $valid): Builder => $valid->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->select('id'));
    }
}
