<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Listings\Models\Listing;
use App\Domain\Listings\Models\ListingPhoto;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyPhoto;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The photo each calendar row is known by.
 *
 * A property's cover is used when a browser can load it. When it cannot (a
 * picture imported with an address that is not a safe public https image has
 * no URL at all), the property's next photo is used, then the listing's own
 * selection, so a property with good pictures never shows up blank because
 * its first one is unusable. Only a property with no usable photo gets null,
 * and the screen draws its initials.
 */
class CalendarPhotoTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'EUR', 'timezone' => 'UTC']);
        $this->admin = $this->createUser($this->organization);
    }

    public function test_an_unusable_cover_falls_back_to_the_next_photo_in_the_rail_and_the_grid(): void
    {
        $loft = $this->property('Harbour Loft');
        // The cover, imported over plain http: no address a browser is given.
        $this->photo($loft, ['external_url' => 'http://images.example.com/cover.jpg', 'disk' => 'external', 'path' => 'cover-key', 'is_cover' => true, 'position' => 0]);
        $this->photo($loft, ['disk' => 'public', 'path' => 'photos/loft-kitchen.jpg', 'position' => 1]);

        $rail = $this->rail();
        $this->assertStringContainsString('photos/loft-kitchen.jpg', (string) $rail['Harbour Loft']['photo_url']);

        $grid = $this->grid();
        $this->assertStringContainsString('photos/loft-kitchen.jpg', (string) $grid['Harbour Loft']['photo_url']);
    }

    public function test_a_usable_cover_wins_over_the_other_photos(): void
    {
        $loft = $this->property('Harbour Loft');
        $this->photo($loft, ['disk' => 'public', 'path' => 'photos/first.jpg', 'position' => 0]);
        $this->photo($loft, ['external_url' => 'https://images.example.com/chosen.jpg', 'disk' => 'external', 'path' => 'chosen-key', 'is_cover' => true, 'position' => 3]);

        $this->assertSame('https://images.example.com/chosen.jpg', $this->rail()['Harbour Loft']['photo_url']);
        $this->assertSame('https://images.example.com/chosen.jpg', $this->grid()['Harbour Loft']['photo_url']);
    }

    public function test_a_listing_with_no_usable_property_photo_uses_its_own_selection(): void
    {
        $attic = $this->property('Attic Room');
        $this->photo($attic, ['external_url' => 'http://images.example.com/broken.jpg', 'disk' => 'external', 'path' => 'broken-key', 'position' => 0]);

        // A photo kept on another of the account's properties, chosen for this listing.
        $elsewhere = Property::factory()->active()->inTimezone('UTC')->create(['organization_id' => $this->organization->getKey()]);
        $shared = $this->photo($elsewhere, ['disk' => 'public', 'path' => 'photos/shared-view.jpg', 'position' => 0]);

        ListingPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'listing_id' => Listing::query()->where('property_id', $attic->getKey())->value('id'),
            'property_photo_id' => $shared->getKey(),
            'position' => 0,
        ]);

        $this->assertStringContainsString('photos/shared-view.jpg', (string) $this->rail()['Attic Room']['photo_url']);
    }

    public function test_a_property_with_no_usable_photo_reports_none(): void
    {
        $this->property('Bare Flat');
        $broken = $this->property('Broken Flat');
        $this->photo($broken, ['external_url' => 'http://images.example.com/only.jpg', 'disk' => 'external', 'path' => 'only-key', 'position' => 0]);

        $rail = $this->rail();
        $this->assertNull($rail['Bare Flat']['photo_url']);
        $this->assertNull($rail['Broken Flat']['photo_url']);

        $grid = $this->grid();
        $this->assertArrayHasKey('photo_url', $grid['Bare Flat']);
        $this->assertNull($grid['Bare Flat']['photo_url']);
    }

    private function property(string $name): Property
    {
        $property = Property::factory()->active()->inTimezone('UTC')->create([
            'organization_id' => $this->organization->getKey(),
            'name' => $name,
            'base_rate' => 12000,
        ]);
        Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'EUR',
            'name' => $name,
        ]);

        return $property;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function photo(Property $property, array $attributes): PropertyPhoto
    {
        return PropertyPhoto::query()->create($attributes + [
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
        ]);
    }

    /** @return array<string, array<string, mixed>> keyed by listing name */
    private function rail(): array
    {
        return collect($this->actingAsUser($this->admin, $this->organization)
            ->getJson('/api/v1/calendar/listings')
            ->assertOk()
            ->json('data'))
            ->keyBy('listing_name')
            ->all();
    }

    /** @return array<string, array<string, mixed>> keyed by listing name */
    private function grid(): array
    {
        $today = CarbonImmutable::today();

        return collect($this->actingAsUser($this->admin, $this->organization)
            ->getJson(sprintf('/api/v1/calendar?from=%s&to=%s', $today->toDateString(), $today->addDays(7)->toDateString()))
            ->assertOk()
            ->json('listings'))
            ->keyBy('listing_name')
            ->all();
    }
}
