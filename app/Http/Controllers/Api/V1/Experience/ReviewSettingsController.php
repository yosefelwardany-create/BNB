<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Experience;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Integrations\Contracts\ChannelAdapterInterface;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Integrations\Registries\ChannelAdapterRegistry;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Jobs\ImportChannelReviews;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Reviews\Services\ReviewAutoReplies;
use App\Domain\Users\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Reviews screen's settings: which properties it covers, and how the bot
 * answers each one's reviews.
 *
 * "Which properties" is one choice per account. It decides what the screen
 * shows and adds up, which reviews the import brings in, and which the bot
 * may answer; none chosen is every property.
 *
 * Each property's reply mode is Off unless a person chose otherwise, and only
 * somebody with `reviews.auto_reply` may choose. Every property is listed with
 * the channels its reviews come from and whether each takes a reply from
 * here, so the screen can say "saved here only" before anybody writes one.
 */
class ReviewSettingsController extends Controller
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly ChannelAdapterRegistry $adapters,
    ) {}

    public function show(): JsonResponse
    {
        $this->authorize('viewAny', Review::class);

        return response()->json(['data' => $this->settings()]);
    }

    /**
     * Choose the properties. An empty list is every property.
     *
     * Reviews of a property that has just been added are brought in now,
     * rather than waiting for the hourly import, which reads only the last
     * month again.
     */
    public function selectProperties(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_ids' => ['present', 'array'],
            'property_ids.*' => ['string', 'size:26', Rule::exists('properties', 'id')->where('organization_id', $this->organization()->getKey())],
        ]);

        $before = ReviewPreference::selectedPropertyIds();
        $chosen = array_values(array_unique($data['property_ids']));
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        if ($restricted !== null && array_diff($chosen, $restricted) !== []) {
            abort(403, 'You can only choose properties you have access to.');
        }

        ReviewPreference::query()->updateOrCreate(
            ['organization_id' => $this->organization()->getKey()],
            ['property_ids' => $chosen === [] ? null : $chosen, 'updated_by_id' => $this->currentUser()->getKey()],
        );

        $widened = $before !== null && ($chosen === [] || array_diff($chosen, $before) !== []);

        if ($widened) {
            $this->importNow($chosen === [] ? null : array_values(array_diff($chosen, $before)));
        }

        return response()->json(['data' => $this->settings()]);
    }

    /**
     * Off, Draft for approval or Automatic, for one property.
     */
    public function replyMode(Request $request, Property $property, AuditLogger $audit): JsonResponse
    {
        $this->authorize('view', $property);

        $data = $request->validate([
            'mode' => ['required', Rule::in(ReviewReplySetting::MODES)],
        ]);

        $previous = ReviewReplySetting::modeFor($property->getKey());
        ReviewReplySetting::choose($property, $data['mode'], $this->currentUser()->getKey());

        if ($previous !== $data['mode']) {
            $audit->record(
                action: 'review.reply_mode_changed',
                subject: $property,
                description: sprintf('Review replies for %s set to %s.', $property->name, $this->modeLabel($data['mode'])),
                context: ['from' => $previous, 'to' => $data['mode']],
            );
        }

        return response()->json(['data' => $this->settings()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $selected = ReviewPreference::selectedPropertyIds();
        $restricted = $this->access->restrictedPropertyIds($this->currentUser());

        $properties = Property::query()
            ->visibleTo($restricted)
            ->orderBy('name')
            ->get(['id', 'name', 'status']);

        $modes = ReviewReplySetting::query()->get()->keyBy('property_id');
        $channels = $this->channelsByProperty($properties->modelKeys());
        $ai = ReviewAutoReplies::liveProvider(app(AIProviderRegistry::class));

        return [
            'property_ids' => $selected,
            'can_choose_reply_mode' => $this->access->allows($this->currentUser(), 'reviews.auto_reply'),
            // Without a live AI the bot writes a plain template, and every
            // draft waits for a person whatever the mode.
            'ai_live' => $ai !== null,
            'ai_name' => $ai?->displayName(),
            'properties' => $properties->map(fn (Property $property): array => [
                'id' => $property->id,
                'name' => $property->name,
                'selected' => $selected === null || in_array($property->id, $selected, true),
                'reply_mode' => $modes->get($property->id)?->mode ?? ReviewReplySetting::OFF,
                'reply_mode_since' => $modes->get($property->id)?->mode_since?->toIso8601String(),
                'channels' => $channels[$property->id] ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * The connections each property's reviews come through, and whether each
     * can post a reply.
     *
     * @param  list<string>  $propertyIds
     * @return array<string, list<array{channel: string, name: string, reads_reviews: bool, posts_replies: bool}>>
     */
    private function channelsByProperty(array $propertyIds): array
    {
        $mappings = ChannelListing::query()
            ->whereIn('property_id', $propertyIds)
            ->with('account')
            ->get();

        $byProperty = [];

        foreach ($mappings as $mapping) {
            $account = $mapping->account;

            if ($account === null || ! $this->adapters->has((string) $account->channel)) {
                continue;
            }

            $adapter = $this->adapters->make((string) $account->channel);

            $byProperty[$mapping->property_id][$account->getKey()] = [
                'channel' => (string) $account->channel,
                'name' => $adapter->displayName(),
                'reads_reviews' => $adapter->supports(ChannelAdapterInterface::CAPABILITY_REVIEWS),
                'posts_replies' => $adapter->supports(ChannelAdapterInterface::CAPABILITY_REVIEW_REPLIES),
            ];
        }

        return array_map('array_values', $byProperty);
    }

    /**
     * Read the reviews of newly chosen properties now, through every
     * connection that hands reviews over and is linked to one of them.
     *
     * @param  list<string>|null  $propertyIds  null for every property
     */
    private function importNow(?array $propertyIds): void
    {
        $accounts = ChannelAccount::query()
            ->where('status', ChannelAccount::STATUS_CONNECTED)
            ->whereHas('listings', fn ($query) => $propertyIds === null ? $query : $query->whereIn('property_id', $propertyIds))
            ->get();

        foreach ($accounts as $account) {
            if ($this->adapters->has((string) $account->channel)
                && $this->adapters->make((string) $account->channel)->supports(ChannelAdapterInterface::CAPABILITY_REVIEWS)) {
                ImportChannelReviews::dispatch($account->getKey());
            }
        }
    }

    private function modeLabel(string $mode): string
    {
        return match ($mode) {
            ReviewReplySetting::DRAFT => 'Draft for approval',
            ReviewReplySetting::AUTOMATIC => 'Automatic',
            default => 'Off',
        };
    }
}
