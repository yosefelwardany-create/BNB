<?php

declare(strict_types=1);

namespace Tests\Feature\Reviews;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Jobs\ImportChannelReviews;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Models\ReviewPreference;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * "Which properties" and each property's reply mode, on the Reviews screen.
 */
class ReviewSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Property $loft;

    private Property $studio;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization();
        $this->loft = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Harbour Loft']);
        $this->studio = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'name' => 'Garden Studio']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        Http::preventStrayRequests();
    }

    public function test_every_property_starts_selected_and_off(): void
    {
        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/review-settings')
            ->assertOk()
            ->assertJsonPath('data.property_ids', null)
            ->assertJsonPath('data.can_choose_reply_mode', true)
            ->assertJsonPath('data.ai_live', false)
            ->assertJsonPath('data.properties.0.name', 'Garden Studio')
            ->assertJsonPath('data.properties.0.selected', true)
            ->assertJsonPath('data.properties.0.reply_mode', 'off')
            ->assertJsonPath('data.properties.1.reply_mode', 'off');
    }

    public function test_the_property_selection_is_kept_for_the_account_and_drives_what_is_shown(): void
    {
        $this->review($this->loft, 'rev-loft', 10);
        $this->review($this->studio, 'rev-studio', 6);

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => [$this->loft->getKey()]])
            ->assertOk()
            ->assertJsonPath('data.property_ids', [$this->loft->getKey()]);

        // Kept on the server, for the account: another person sees it too.
        $colleague = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $this->actingAsUser($colleague, $this->organization)
            ->getJson('/api/v1/review-settings')
            ->assertJsonPath('data.property_ids', [$this->loft->getKey()]);

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reviews')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.property_id', $this->loft->getKey());

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reviews/summary')
            ->assertOk()
            ->assertJsonPath('data.reviews', 1)
            ->assertJsonPath('data.average_out_of_five', 5)
            ->assertJsonCount(12, 'data.trend.months');

        // Back to every property.
        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.property_ids', null);

        $this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/reviews/summary')
            ->assertJsonPath('data.reviews', 2);
    }

    public function test_a_property_of_another_account_cannot_be_chosen(): void
    {
        $other = $this->createOrganization();
        $theirs = Property::factory()->active()->create(['organization_id' => $other->getKey()]);

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => [$theirs->getKey()]])
            ->assertStatus(422);

        $this->assertSame(0, ReviewPreference::query()->withoutGlobalScopes()->count());
    }

    public function test_choosing_a_property_again_brings_its_reviews_in_now(): void
    {
        Queue::fake();

        $account = ChannelAccount::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel' => 'channex',
            'name' => 'Channex',
            'status' => ChannelAccount::STATUS_CONNECTED,
            'credentials' => ['access_token' => 'test-key'],
        ]);
        $listing = Listing::factory()->published()->create(['organization_id' => $this->organization->getKey(), 'property_id' => $this->studio->getKey()]);
        ChannelListing::query()->create([
            'organization_id' => $this->organization->getKey(),
            'channel_account_id' => $account->getKey(),
            'listing_id' => $listing->getKey(),
            'property_id' => $this->studio->getKey(),
            'external_listing_id' => 'room-type-1',
            'is_active' => true,
        ]);

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => [$this->loft->getKey()]])
            ->assertOk();
        Queue::assertNotPushed(ImportChannelReviews::class);

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => [$this->loft->getKey(), $this->studio->getKey()]])
            ->assertOk();
        Queue::assertPushed(ImportChannelReviews::class, fn (ImportChannelReviews $job): bool => $job->channelAccountId === $account->getKey());
    }

    public function test_a_reply_mode_is_chosen_per_property_and_audited(): void
    {
        $this->actingAsUser($this->admin, $this->organization)
            ->putJson("/api/v1/review-settings/properties/{$this->loft->getKey()}", ['mode' => 'automatic'])
            ->assertOk()
            ->assertJsonPath('data.properties.1.name', 'Harbour Loft')
            ->assertJsonPath('data.properties.1.reply_mode', 'automatic')
            ->assertJsonPath('data.properties.0.reply_mode', 'off');

        $setting = ReviewReplySetting::query()->sole();
        $this->assertNotNull($setting->mode_since);
        $this->assertSame(1, AuditLog::query()->where('action', 'review.reply_mode_changed')->count());

        $this->actingAsUser($this->admin, $this->organization)
            ->putJson("/api/v1/review-settings/properties/{$this->loft->getKey()}", ['mode' => 'sometimes'])
            ->assertStatus(422);
    }

    public function test_choosing_a_reply_mode_needs_the_auto_reply_permission(): void
    {
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);

        $this->actingAsUser($agent, $this->organization)
            ->getJson('/api/v1/review-settings')
            ->assertOk()
            ->assertJsonPath('data.can_choose_reply_mode', false);

        $this->actingAsUser($agent, $this->organization)
            ->putJson("/api/v1/review-settings/properties/{$this->loft->getKey()}", ['mode' => 'automatic'])
            ->assertForbidden();

        $this->actingAsUser($agent, $this->organization)
            ->putJson('/api/v1/review-settings/properties', ['property_ids' => [$this->loft->getKey()]])
            ->assertForbidden();

        $this->assertSame(ReviewReplySetting::OFF, ReviewReplySetting::modeFor($this->loft->getKey()));
    }

    private function review(Property $property, string $id, int $outOfTen): Review
    {
        return Review::query()->forceCreate([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'source' => 'channex',
            'external_id' => $id,
            'direction' => Review::GUEST_TO_HOST,
            'rating' => $outOfTen,
            'rating_value' => $outOfTen,
            'rating_scale' => 10,
            'public_comment' => 'A stay.',
            'status' => Review::PUBLISHED,
            'submitted_at' => now()->subDays(3),
        ]);
    }
}
