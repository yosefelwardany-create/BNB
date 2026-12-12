<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Services;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;

/**
 * A person choosing how the bot answers one property's reviews.
 *
 * Both roads come through here — the Reviews screen's per-property choice and
 * the Agents page's switch for several agents at once — so the stamp and the
 * audit row cannot differ between them. Who may choose is the caller's to
 * check (`reviews.auto_reply` and sight of the property).
 */
class ReviewReplyModes
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Record the choice. Returns whether the mode changed.
     */
    public function choose(Property $property, string $mode, User $by): bool
    {
        $previous = ReviewReplySetting::modeFor($property->getKey());
        ReviewReplySetting::choose($property, $mode, $by->getKey());

        if ($previous === $mode) {
            return false;
        }

        $this->audit->record(
            action: 'review.reply_mode_changed',
            subject: $property,
            description: sprintf('Review replies for %s set to %s.', $property->name, self::label($mode)),
            context: ['from' => $previous, 'to' => $mode],
        );

        return true;
    }

    public static function label(string $mode): string
    {
        return match ($mode) {
            ReviewReplySetting::DRAFT => 'Draft for approval',
            ReviewReplySetting::AUTOMATIC => 'Automatic',
            default => 'Off',
        };
    }
}
