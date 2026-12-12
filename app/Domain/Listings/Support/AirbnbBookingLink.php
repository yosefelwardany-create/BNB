<?php

declare(strict_types=1);

namespace App\Domain\Listings\Support;

use Carbon\CarbonImmutable;

/**
 * A listing's Airbnb booking link: the page a guest books it on.
 *
 * Staff paste it to guests, so only an address that is plainly Airbnb's is
 * accepted: https, on `airbnb.<tld>` or `www.airbnb.<tld>` (`airbnb.com`,
 * `airbnb.co.uk`, `airbnb.com.au`...) or Airbnb's short links on `abnb.me`.
 * No user name or password in it, no port, nothing that could make a guest
 * land somewhere else.
 *
 * With no link typed, one can be worked out from the Airbnb listing id a
 * channel gave: `https://www.airbnb.com/rooms/{id}`. The screens call that
 * one derived, so nobody mistakes a guess for a link somebody checked.
 */
final class AirbnbBookingLink
{
    public const MAX_LENGTH = 500;

    /** `airbnb.com`, `www.airbnb.fr`, `airbnb.co.uk`, `www.airbnb.com.au`. */
    private const AIRBNB_HOST = '/^(?:www\.)?airbnb\.(?:[a-z]{2,3})(?:\.[a-z]{2})?$/';

    private const SHORT_HOST = 'abnb.me';

    /** A listing page: `/rooms/123` or `/rooms/plus/123`. */
    private const ROOMS_PATH = '#^/rooms/(?:plus/)?(\d{3,20})/?$#';

    /**
     * The address, tidied, or null when it is not an Airbnb booking link
     * this accepts. {@see problem()} says why.
     */
    public static function normalise(?string $url): ?string
    {
        return self::problem($url) === null ? trim((string) $url) : null;
    }

    /**
     * Why an address is refused, in words for the person who typed it, or
     * null when it is fine.
     */
    public static function problem(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return 'Paste the listing’s Airbnb link.';
        }

        if (mb_strlen($url) > self::MAX_LENGTH) {
            return 'That link is too long.';
        }

        if (preg_match('/\s/', $url) === 1) {
            return 'A link has no spaces in it.';
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return 'That is not a web address. It should start with https://';
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return 'Use the https:// address Airbnb gives you.';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return 'That link carries a login or a port; copy the plain address from Airbnb.';
        }

        if (! self::isAirbnbHost($parts['host'])) {
            return 'Only airbnb.com (or another Airbnb country site) and abnb.me links can be saved here.';
        }

        return null;
    }

    public static function isAirbnbHost(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        return $host === self::SHORT_HOST || preg_match(self::AIRBNB_HOST, $host) === 1;
    }

    /**
     * The booking page worked out from an Airbnb listing id, or null when
     * the id is not one (Airbnb's are digits).
     */
    public static function fromListingId(mixed $id): ?string
    {
        $id = is_int($id) ? (string) $id : (is_string($id) ? trim($id) : '');

        return preg_match('/^\d{3,20}$/', $id) === 1 ? 'https://www.airbnb.com/rooms/'.$id : null;
    }

    /** The Airbnb listing id in a `/rooms/` link, or null for any other page. */
    public static function roomsId(?string $url): ?string
    {
        $parts = parse_url(trim((string) $url));

        if (! is_array($parts) || ! isset($parts['host']) || ! self::isAirbnbHost($parts['host']) || strtolower($parts['host']) === self::SHORT_HOST) {
            return null;
        }

        return preg_match(self::ROOMS_PATH, $parts['path'] ?? '', $match) === 1 ? $match[1] : null;
    }

    /**
     * The same link opening on the guest's dates and party, for a `/rooms/`
     * page; any other page (a short link cannot be told apart) is returned
     * as it is. Anything else in the address is kept.
     */
    public static function withStay(string $url, ?CarbonImmutable $checkIn, ?CarbonImmutable $checkOut, ?int $adults): string
    {
        if (self::roomsId($url) === null || $checkIn === null || $checkOut === null || $checkOut->lessThanOrEqualTo($checkIn)) {
            return $url;
        }

        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        unset($query['check_in'], $query['check_out'], $query['adults']);

        $query['check_in'] = $checkIn->toDateString();
        $query['check_out'] = $checkOut->toDateString();

        if ($adults !== null && $adults > 0) {
            $query['adults'] = $adults;
        }

        return 'https://'.$parts['host'].($parts['path'] ?? '').'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
