<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Messaging\Support\ScheduleTiming;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * A reusable message with placeholders.
 *
 * Templates are localised: a guest who booked in French gets the French
 * version, falling back to the organization's default language. The fallback
 * is explicit rather than silent so a missing translation is visible.
 */
class MessageTemplate extends BaseModel
{
    use BelongsToOrganization, HasFactory;

    protected $fillable = [
        'organization_id', 'name', 'code', 'description', 'category',
        'subject', 'body', 'language', 'translation_of_id',
        'transport', 'property_ids', 'channels', 'is_active', 'created_by_id',
        'property_id', 'schedule_anchor', 'schedule_offset_minutes', 'schedule_time', 'schedule_at',
    ];

    protected function casts(): array
    {
        return [
            'property_ids' => 'array',
            'channels' => 'array',
            'is_active' => 'boolean',
            'schedule_offset_minutes' => 'integer',
        ];
    }

    protected $attributes = [
        'language' => 'en',
        'transport' => 'channel',
        'is_active' => true,
    ];

    public function translations(): HasMany
    {
        return $this->hasMany(self::class, 'translation_of_id');
    }

    public function translationOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'translation_of_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** The property a scheduled template was written for. */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /** Where it has been switched on, and by whom. */
    public function activations(): HasMany
    {
        return $this->hasMany(ScheduledTemplateActivation::class);
    }

    /** Templates that carry a timing rule: sent on their own, once switched on. */
    public function scopeScheduled(Builder $query): Builder
    {
        return $query->whereNotNull('schedule_anchor');
    }

    /** When it is sent, or null for an ordinary template. */
    public function scheduleTiming(): ?ScheduleTiming
    {
        if ($this->schedule_anchor === null) {
            return null;
        }

        try {
            return ScheduleTiming::fromArray([
                'anchor' => $this->schedule_anchor,
                'offset_minutes' => $this->schedule_offset_minutes ?? 0,
                'time' => $this->schedule_time,
                'at' => $this->schedule_at,
            ]);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Pick the right language variant, preferring the guest's.
     */
    public function forLanguage(?string $language): self
    {
        if ($language === null || $language === $this->language) {
            return $this;
        }

        $translation = $this->translations()
            ->where('language', $language)
            ->where('is_active', true)
            ->first();

        return $translation ?? $this;
    }

    public function appliesToProperty(?string $propertyId): bool
    {
        $properties = $this->property_ids;

        if ($properties === null || $properties === [] || $propertyId === null) {
            return true;
        }

        return in_array($propertyId, $properties, true);
    }
}
