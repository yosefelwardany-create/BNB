<?php

declare(strict_types=1);

namespace Tests\Unit\Listings;

use App\Domain\Listings\Support\AirbnbBookingLink;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which Airbnb booking links can be saved, and the same link opening on a
 * guest's dates. The listing ids here are made up.
 */
class AirbnbBookingLinkTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        yield 'a listing page' => ['https://www.airbnb.com/rooms/12345678'];
        yield 'without www' => ['https://airbnb.com/rooms/12345678'];
        yield 'a country site' => ['https://www.airbnb.co.uk/rooms/12345678?source_impression_id=p3'];
        yield 'another country site' => ['https://www.airbnb.fr/rooms/plus/12345678'];
        yield 'a short link' => ['https://abnb.me/AbCdEf123'];
        yield 'a capitalised host' => ['https://WWW.AIRBNB.COM/rooms/12345678'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'plain http' => ['http://www.airbnb.com/rooms/12345678', 'https://'];
        yield 'another site' => ['https://www.example.com/rooms/12345678', 'Only airbnb.com'];
        yield 'an airbnb lookalike' => ['https://airbnb.com.example.net/rooms/1', 'Only airbnb.com'];
        yield 'a prefix lookalike' => ['https://myairbnb.com/rooms/12345678', 'Only airbnb.com'];
        yield 'a subdomain' => ['https://evil.airbnb.com.example/rooms/1', 'Only airbnb.com'];
        yield 'a login in it' => ['https://user:secret@www.airbnb.com/rooms/1', 'login'];
        yield 'a port' => ['https://www.airbnb.com:8443/rooms/1', 'port'];
        yield 'not an address' => ['airbnb.com/rooms/12345678', 'web address'];
        yield 'a script' => ['javascript:alert(1)', 'web address'];
        yield 'spaces' => ['https://www.airbnb.com/rooms/123 456', 'spaces'];
        yield 'empty' => ['  ', 'Paste'];
    }

    #[DataProvider('accepted')]
    public function test_airbnb_links_are_accepted(string $url): void
    {
        $this->assertNull(AirbnbBookingLink::problem($url));
        $this->assertSame(trim($url), AirbnbBookingLink::normalise($url));
    }

    #[DataProvider('refused')]
    public function test_other_links_are_refused_with_a_reason(string $url, string $reason): void
    {
        $this->assertStringContainsString($reason, (string) AirbnbBookingLink::problem($url));
        $this->assertNull(AirbnbBookingLink::normalise($url));
    }

    public function test_too_long_a_link_is_refused(): void
    {
        $this->assertSame('That link is too long.', AirbnbBookingLink::problem('https://www.airbnb.com/rooms/1?x='.str_repeat('a', 600)));
    }

    public function test_a_link_is_worked_out_only_from_a_real_airbnb_listing_id(): void
    {
        $this->assertSame('https://www.airbnb.com/rooms/12345678', AirbnbBookingLink::fromListingId('12345678'));
        $this->assertSame('https://www.airbnb.com/rooms/12345678', AirbnbBookingLink::fromListingId(12345678));
        $this->assertNull(AirbnbBookingLink::fromListingId('c0ffee00-0000-4000-8000-000000000001'));
        $this->assertNull(AirbnbBookingLink::fromListingId('12'));
        $this->assertNull(AirbnbBookingLink::fromListingId(null));
    }

    public function test_the_listing_id_is_read_from_a_rooms_link_only(): void
    {
        $this->assertSame('12345678', AirbnbBookingLink::roomsId('https://www.airbnb.co.uk/rooms/12345678?adults=2'));
        $this->assertSame('12345678', AirbnbBookingLink::roomsId('https://www.airbnb.com/rooms/plus/12345678/'));
        $this->assertNull(AirbnbBookingLink::roomsId('https://abnb.me/AbCdEf123'));
        $this->assertNull(AirbnbBookingLink::roomsId('https://www.airbnb.com/users/show/12345678'));
        $this->assertNull(AirbnbBookingLink::roomsId('https://www.example.com/rooms/12345678'));
    }

    public function test_the_guests_dates_and_party_are_added_to_a_rooms_link_keeping_the_rest(): void
    {
        $url = AirbnbBookingLink::withStay(
            'https://www.airbnb.com/rooms/12345678?check_in=2020-01-01&source=share#photos',
            CarbonImmutable::parse('2027-06-10'),
            CarbonImmutable::parse('2027-06-14'),
            3,
        );

        $this->assertSame('https://www.airbnb.com/rooms/12345678?source=share&check_in=2027-06-10&check_out=2027-06-14&adults=3#photos', $url);
    }

    public function test_a_short_link_or_missing_dates_leave_the_link_as_it_is(): void
    {
        $in = CarbonImmutable::parse('2027-06-10');
        $out = CarbonImmutable::parse('2027-06-14');

        $this->assertSame('https://abnb.me/AbCdEf123', AirbnbBookingLink::withStay('https://abnb.me/AbCdEf123', $in, $out, 2));
        $this->assertSame('https://www.airbnb.com/rooms/12345678', AirbnbBookingLink::withStay('https://www.airbnb.com/rooms/12345678', null, $out, 2));
        $this->assertSame('https://www.airbnb.com/rooms/12345678', AirbnbBookingLink::withStay('https://www.airbnb.com/rooms/12345678', $out, $in, 2));
        $this->assertSame(
            'https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14',
            AirbnbBookingLink::withStay('https://www.airbnb.com/rooms/12345678', $in, $out, null),
        );
    }
}
