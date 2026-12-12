<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Reservations\Services\CancellationStanding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A cancellation policy the channel names on a Channex booking is kept with
 * the booking, and one it does not name is never made up. Channex is faked;
 * every id and name is made up.
 */
class ChannelCancellationPolicyImportTest extends TestCase
{
    use FakesChannexBooking;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChannexBooking();
    }

    public function test_a_booking_without_a_policy_keeps_none_and_says_the_channel_did_not_provide_one(): void
    {
        $reservation = $this->deliver($this->revision('rev-1'));

        $this->assertArrayNotHasKey('cancellation_policy', $reservation->source_metadata ?? []);
        $standing = app(CancellationStanding::class)->evaluate($reservation);
        $this->assertSame('unknown', $standing['status']);
        $this->assertSame(CancellationStanding::NOT_PROVIDED, $standing['message']);
    }

    public function test_a_named_policy_is_kept_and_read_as_airbnbs_published_rules(): void
    {
        $reservation = $this->deliver($this->revision('rev-1', ['meta' => ['cancellation_policy' => 'firm']]));

        $this->assertSame(['name' => 'firm'], $reservation->source_metadata['cancellation_policy']);
        $standing = app(CancellationStanding::class)->evaluate($reservation);
        $this->assertSame('known', $standing['status']);
        $this->assertSame('Firm', $standing['policy']['name']);
        $this->assertTrue($standing['estimate']);
    }

    public function test_a_policy_named_on_a_later_revision_is_kept_and_one_left_out_later_is_not_forgotten(): void
    {
        $this->deliver($this->revision('rev-1'));
        $reservation = $this->deliver($this->revision('rev-2', ['status' => 'modified', 'cancellation_policy' => 'strict']));
        $this->assertSame(['name' => 'strict'], $reservation->source_metadata['cancellation_policy']);

        $reservation = $this->deliver($this->revision('rev-3', ['status' => 'modified']));
        $this->assertSame(['name' => 'strict'], $reservation->source_metadata['cancellation_policy']);
    }
}
