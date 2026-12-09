<?php

declare(strict_types=1);

namespace Tests\Unit\Reservations;

use App\Domain\Integrations\Providers\Channels\ChannexChannelAdapter;
use App\Domain\Reservations\Models\ReservationAdjustment;
use App\Domain\Reservations\Services\BookedRate;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The booked nightly rate and the price of a change.
 *
 * Booked rate = (total − cleaning − fees − taxes) ÷ nights, or the nightly
 * prices ÷ nights where they are stored, shown with its working. A change
 * carries cleaning, fees and taxes over and re-prices the nights. Amounts are
 * minor units; every figure here is made up.
 */
class BookedRateTest extends TestCase
{
    public function test_the_booked_rate_is_the_total_less_cleaning_and_fees_divided_by_the_nights(): void
    {
        // 1,240.00 total, 120.00 cleaning, 35.00 fees, 7 nights of 155.00.
        $booked = BookedRate::breakdown(124000, 108500, 12000, 3500, 0, 7, 'EUR');

        $this->assertSame(15500, $booked['nightly_rate']);
        $this->assertSame(108500, $booked['accommodation']);
        $this->assertSame(15500, $booked['extras']);
        $this->assertSame('nights', $booked['basis']);
        $this->assertSame('(1,240.00 − 120.00 cleaning − 35.00 fees) ÷ 7 nights = 155.00', $booked['formula']);
    }

    public function test_without_nightly_prices_the_rate_comes_from_the_total(): void
    {
        $booked = BookedRate::breakdown(124000, null, 12000, 3500, 0, 7, 'EUR');

        $this->assertSame(15500, $booked['nightly_rate']);
        $this->assertSame('total_less_fees', $booked['basis']);
        $this->assertSame('(1,240.00 − 120.00 cleaning − 35.00 fees) ÷ 7 nights = 155.00', $booked['formula']);
    }

    public function test_nightly_prices_that_do_not_add_up_to_the_total_are_shown_as_what_they_are(): void
    {
        // The nights add up to 1,050.00 while the total less fees is 1,085.00:
        // the nightly prices are the rate, and the working says so.
        $booked = BookedRate::breakdown(124000, 105000, 12000, 3500, 0, 7, 'EUR');

        $this->assertSame(15000, $booked['nightly_rate']);
        $this->assertSame('1,050.00 in nightly prices ÷ 7 nights = 150.00', $booked['formula']);
        $this->assertSame(19000, $booked['extras']);
    }

    public function test_the_rate_rounds_half_up_to_the_currencys_minor_unit(): void
    {
        // 1,000.00 over 3 nights is 333.333…; 1,000.01 over 2 is 500.005.
        $this->assertSame(33333, BookedRate::breakdown(100000, null, 0, 0, 0, 3, 'EUR')['nightly_rate']);
        $this->assertSame(50001, BookedRate::breakdown(100001, null, 0, 0, 0, 2, 'EUR')['nightly_rate']);
        // A currency without minor units keeps none.
        $this->assertSame('10,000 ÷ 3 nights = 3,333', BookedRate::breakdown(10000, null, 0, 0, 0, 3, 'JPY')['formula']);
    }

    public function test_a_booking_without_a_price_says_there_is_no_rate(): void
    {
        $booked = BookedRate::breakdown(0, null, 0, 0, 0, 4, 'EUR');

        $this->assertNull($booked['nightly_rate']);
        $this->assertSame('none', $booked['basis']);
        $this->assertStringContainsString('No price is stored', $booked['formula']);
    }

    public function test_new_dates_alone_keep_the_booked_rate_and_carry_the_fees_over(): void
    {
        $booked = BookedRate::breakdown(124000, null, 12000, 3500, 0, 7, 'EUR');

        $preview = BookedRate::preview($booked, 9);

        $this->assertSame(15500, $preview['nightly_rate']);
        $this->assertSame(15500 * 9 + 15500, $preview['total']);
        $this->assertSame(31000, $preview['difference']);
        $this->assertSame(ReservationAdjustment::BASIS_KEPT_RATE, $preview['price_basis']);
        $this->assertSame('155.00 × 9 nights + 155.00 cleaning, fees and taxes = 1,550.00', $preview['formula']);
    }

    public function test_a_new_total_gives_the_nightly_rate(): void
    {
        $booked = BookedRate::breakdown(124000, null, 12000, 3500, 0, 7, 'EUR');

        $preview = BookedRate::preview($booked, 5, total: 100000);

        // (1,000.00 − 155.00) ÷ 5 = 169.00
        $this->assertSame(16900, $preview['nightly_rate']);
        $this->assertSame(-24000, $preview['difference']);
        $this->assertSame(ReservationAdjustment::BASIS_TOTAL, $preview['price_basis']);
        $this->assertSame('(1,000.00 − 155.00 cleaning, fees and taxes) ÷ 5 nights = 169.00', $preview['formula']);
    }

    public function test_a_new_nightly_rate_gives_the_total(): void
    {
        $booked = BookedRate::breakdown(124000, null, 12000, 3500, 0, 7, 'EUR');

        $preview = BookedRate::preview($booked, 7, nightlyRate: 17000);

        $this->assertSame(17000 * 7 + 15500, $preview['total']);
        $this->assertSame(10500, $preview['difference']);
        $this->assertSame(ReservationAdjustment::BASIS_NIGHTLY_RATE, $preview['price_basis']);
    }

    public function test_a_change_that_cannot_be_priced_is_refused_with_the_reason(): void
    {
        $booked = BookedRate::breakdown(124000, null, 12000, 3500, 0, 7, 'EUR');

        foreach ([
            fn () => BookedRate::preview($booked, 0),
            fn () => BookedRate::preview($booked, 3, total: 10000),
            fn () => BookedRate::preview(BookedRate::breakdown(0, null, 0, 0, 0, 4, 'EUR'), 3),
            fn () => BookedRate::preview($booked, 3, nightlyRate: -100),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail('Attempt '.$i.' should have been refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_channex_revision_gives_its_stay_rate_and_airbnb_payout(): void
    {
        $stay = ChannexChannelAdapter::stayOf([
            'type' => 'booking_revision',
            'id' => 'rev-fake-1',
            'attributes' => [
                'booking_id' => 'bk-fake-1',
                'status' => 'modified',
                'arrival_date' => '2027-03-01',
                'departure_date' => '2027-03-04',
                'amount' => '480.00',
                'ota_commission' => '72.00',
                'currency' => 'eur',
                'occupancy' => ['adults' => 2, 'children' => 1],
                'rooms' => [['days' => ['2027-03-01' => '140.00', '2027-03-02' => '140.00', '2027-03-03' => '150.00']]],
            ],
        ]);

        $this->assertSame('rev-fake-1', $stay['revision_id']);
        $this->assertSame('bk-fake-1', $stay['booking_id']);
        $this->assertSame(3, $stay['nights']);
        $this->assertSame(3, $stay['guests']);
        $this->assertSame('EUR', $stay['currency']);
        $this->assertSame(48000, $stay['total']);
        $this->assertSame(14333, $stay['nightly_rate']);
        $this->assertSame('nightly_prices', $stay['nightly_basis']);
        $this->assertSame(40800, $stay['payout']);
    }
}
