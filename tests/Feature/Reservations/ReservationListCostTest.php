<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Listings\Models\Listing;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Properties\Models\PropertyPhoto;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The reservations page costs the same whether it shows one booking or a page
 * of them. Every query is a round trip to a database that is not next door,
 * so one per row is most of a second on a full page.
 */
class ReservationListCostTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $staff;

    /** @var list<Listing> */
    private array $listings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->staff = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);

        foreach (range(1, 3) as $ignored) {
            $property = Property::factory()->active()->create([
                'organization_id' => $this->organization->getKey(),
                'currency' => 'CAD',
                'base_rate' => 10000,
                'max_occupancy' => 4,
            ]);
            $this->listings[] = Listing::factory()->published()->create([
                'organization_id' => $this->organization->getKey(),
                'property_id' => $property->getKey(),
                'currency' => 'CAD',
                'minimum_nights' => 1,
            ]);
        }
    }

    public function test_the_list_costs_the_same_however_many_rows_it_has(): void
    {
        $this->book('Ana', $this->listings[0], 20);
        $this->asStaff()->getJson('/api/v1/reservations')->assertOk();
        $one = $this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/reservations')->assertOk());

        $this->book('Ben', $this->listings[1], 30);
        $this->book('Cy', $this->listings[2], 40);
        $this->book('Dee', $this->listings[0], 50);
        $this->book('Eve', $this->listings[1], 60);

        $five = $this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/reservations')
            ->assertOk()
            ->assertJsonCount(5, 'data'));

        $this->assertSame(count($one), count($five), implode("\n", array_diff($five, $one)) ?: implode("\n", $five));
    }

    public function test_each_booking_carries_its_property_cover_for_one_query_a_page(): void
    {
        // Two photos on the first property, the second chosen as its cover;
        // one on the second, never chosen; none on the third.
        $this->photo($this->listings[0], 'https://images.example.test/first-hall.jpg', position: 0);
        $this->photo($this->listings[0], 'https://images.example.test/first-cover.jpg', position: 1, cover: true);
        $this->photo($this->listings[1], 'https://images.example.test/second.jpg', position: 0);

        $this->book('Ana', $this->listings[0], 20);
        $this->asStaff()->getJson('/api/v1/reservations')->assertOk();
        $one = $this->queriesDuring(fn () => $this->asStaff()->getJson('/api/v1/reservations')->assertOk());

        $this->book('Ben', $this->listings[1], 30);
        $this->book('Cy', $this->listings[2], 40);
        $this->book('Dee', $this->listings[0], 50);

        $covers = [];
        $four = $this->queriesDuring(function () use (&$covers): void {
            $rows = $this->asStaff()->getJson('/api/v1/reservations')->assertOk()->json('data');

            foreach ($rows as $row) {
                $covers[$row['guest']['first_name']] = $row['cover_photo_url'];
            }
        });

        $this->assertSame(count($one), count($four), implode("\n", array_diff($four, $one)) ?: implode("\n", $four));
        $this->assertSame([
            'Ana' => 'https://images.example.test/first-cover.jpg',
            'Ben' => 'https://images.example.test/second.jpg',
            // No photos: null, so the card draws its own placeholder.
            'Cy' => null,
            'Dee' => 'https://images.example.test/first-cover.jpg',
        ], $covers);
    }

    // ------------------------------------------------------------------

    private function photo(Listing $listing, string $url, int $position, bool $cover = false): void
    {
        PropertyPhoto::query()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $listing->property_id,
            'external_url' => $url,
            'disk' => 'local',
            'path' => 'photos/'.basename($url),
            'mime_type' => 'image/jpeg',
            'position' => $position,
            'is_cover' => $cover,
        ]);
    }

    /** @return list<string> */
    private function queriesDuring(callable $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $callback();
        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        return $sql;
    }

    private function asStaff(): static
    {
        return $this->actingAsUser($this->staff, $this->organization);
    }

    private function book(string $first, Listing $listing, int $startOffset): void
    {
        $start = CarbonImmutable::now()->startOfDay()->addDays($startOffset);

        $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => $first, 'last_name' => 'Silva', 'email' => mb_strtolower($first).'@example.test'],
            bookedAt: CarbonImmutable::now(),
        ));
    }
}
