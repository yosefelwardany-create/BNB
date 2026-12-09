<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Models;

use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Services\ReviewAutoReplies;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How the bot answers one property's reviews.
 *
 * Off unless a person chose otherwise, and a property with no row is Off:
 * nothing creates one except somebody pressing the button. Draft for approval
 * writes a reply and waits for a person. Automatic posts it alone, but only
 * for a stay that had no issue; every other review is still drafted and
 * waits ({@see ReviewAutoReplies}).
 *
 * `mode_since` is when a person last turned it on. Only reviews left from
 * then on are answered, so switching it on is never a request to answer a
 * property's whole history at once.
 */
class ReviewReplySetting extends BaseModel
{
    use BelongsToOrganization;

    public const OFF = 'off';

    public const DRAFT = 'draft';

    public const AUTOMATIC = 'automatic';

    public const MODES = [self::OFF, self::DRAFT, self::AUTOMATIC];

    protected $fillable = ['organization_id', 'property_id', 'mode', 'mode_since', 'updated_by_id'];

    protected $attributes = ['mode' => self::OFF];

    protected function casts(): array
    {
        return ['mode_since' => 'immutable_datetime'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public static function modeFor(?string $propertyId): string
    {
        return self::forProperty($propertyId)?->mode ?? self::OFF;
    }

    public static function forProperty(?string $propertyId): ?self
    {
        return $propertyId === null ? null : self::query()->where('property_id', $propertyId)->first();
    }

    /**
     * Record a person's choice. `mode_since` moves only when the bot is
     * switched on from Off, so moving between Draft and Automatic does not
     * forget the reviews already waiting.
     */
    public static function choose(Property $property, string $mode, ?string $userId): self
    {
        $setting = self::query()->firstOrNew(['property_id' => $property->getKey()]);
        $wasOff = ($setting->mode ?? self::OFF) === self::OFF;

        $setting->fill([
            'organization_id' => $property->organization_id,
            'mode' => $mode,
            'updated_by_id' => $userId,
        ]);

        if ($mode === self::OFF) {
            $setting->mode_since = null;
        } elseif ($wasOff || $setting->mode_since === null) {
            $setting->mode_since = CarbonImmutable::now();
        }

        $setting->save();

        return $setting;
    }
}
