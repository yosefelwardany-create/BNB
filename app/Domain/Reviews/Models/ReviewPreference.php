<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;

/**
 * Which properties an account looks at on the Reviews screen.
 *
 * One row per account. The choice decides what the screen shows and adds up,
 * which reviews are brought in from the channels, and which the bot may
 * answer. None chosen, or no row at all, is every property: that is what the
 * screen showed before there was a choice.
 */
class ReviewPreference extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'property_ids', 'updated_by_id'];

    protected function casts(): array
    {
        return ['property_ids' => 'array'];
    }

    /**
     * The chosen properties, or null for every property.
     *
     * @return list<string>|null
     */
    public static function selectedPropertyIds(): ?array
    {
        $ids = self::query()->value('property_ids');

        if (is_string($ids)) {
            $ids = json_decode($ids, true);
        }

        $ids = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];

        return $ids === [] ? null : $ids;
    }

    public static function includes(?string $propertyId): bool
    {
        $selected = self::selectedPropertyIds();

        return $selected === null || ($propertyId !== null && in_array($propertyId, $selected, true));
    }
}
