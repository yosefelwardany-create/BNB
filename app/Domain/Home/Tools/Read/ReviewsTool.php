<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeAttention;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Reviews\Models\Review;
use Illuminate\Support\Str;

/** Guest reviews nobody has answered yet. */
class ReviewsTool extends Looks
{
    public function __construct(private readonly HomeAttention $attention) {}

    public static function key(): string
    {
        return 'reviews_waiting';
    }

    public function describe(): string
    {
        return 'Guest reviews without a reply';
    }

    public function permissions(): array
    {
        return ['reviews.view|reservations.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $reviews = $this->attention->reviewsWaiting($context);

        return new HomeAnswer(
            $reviews->isEmpty() ? 'Every review has a reply.' : Words::spelled($reviews->count(), 'review has', 'reviews have').' no reply yet.',
            [
                ...($reviews->isEmpty() ? [] : [Blocks::records(null, $reviews->take(15)->map(fn (Review $review): array => Blocks::record(
                    title: $review->scoreLabel() ?? 'A review',
                    subtitle: $review->public_comment === null ? null : Str::limit(trim((string) $review->public_comment), 260),
                    meta: $this->line($this->place($context, $review->property_id), $review->channelLabel(), $review->submitted_at === null ? null : Words::until($review->submitted_at)),
                    tone: $review->isNegative() ? 'warning' : 'neutral',
                    propertyId: $review->property_id,
                    buttons: [Blocks::link('Open the review', '/reviews?review='.$review->getKey())],
                ))->values()->all())]),
                Blocks::coverage($context),
            ],
            open: $reviews->isNotEmpty(),
        );
    }
}
