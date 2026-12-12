<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use App\Domain\Messaging\Support\SuggestionText;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The suggestion of another listing a person puts in a reply: plain, in the
 * account's language, with the dates, the party, the price if wanted and the
 * link. The listing name and link here are made up.
 */
class SuggestionTextTest extends TestCase
{
    public function test_an_english_suggestion_says_what_was_found(): void
    {
        $text = SuggestionText::write(
            'en',
            'Garden Loft',
            CarbonImmutable::parse('2027-06-10'),
            CarbonImmutable::parse('2027-06-14'),
            3,
            Money::of(124000, 'EUR'),
            'https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=3',
        );

        $this->assertSame(
            'Unfortunately the place you asked about isn’t available for your dates, but I have another option for you: '
            .'Garden Loft is available from June 10, 2027 to June 14, 2027 for 3 guests. '
            .'The total for 4 nights comes to about EUR 1,240. '
            .'You can see it and book here: https://www.airbnb.com/rooms/12345678?check_in=2027-06-10&check_out=2027-06-14&adults=3'
            ."\nLet me know if you have any questions.",
            $text,
        );
    }

    public function test_without_a_price_or_a_link_it_offers_to_send_the_link(): void
    {
        $text = SuggestionText::write('en', 'Garden Loft', CarbonImmutable::parse('2027-06-10'), CarbonImmutable::parse('2027-06-11'), 1, null, null, requestedUnavailable: false);

        $this->assertStringStartsWith('Here is another option for your dates: Garden Loft is available', $text);
        $this->assertStringContainsString('for 1 guest.', $text);
        $this->assertStringNotContainsString('EUR', $text);
        $this->assertStringContainsString('I can send you the booking link', $text);
    }

    public function test_it_is_written_in_the_accounts_language_and_falls_back_to_english(): void
    {
        $in = CarbonImmutable::parse('2027-06-10');
        $out = CarbonImmutable::parse('2027-06-12');

        $french = SuggestionText::write('fr', 'Loft', $in, $out, 2, Money::of(30050, 'EUR'), null);
        $this->assertStringContainsString('est disponible du 10 juin 2027 au 12 juin 2027 pour 2 voyageurs.', $french);
        $this->assertStringContainsString('Le total pour 2 nuits est d’environ EUR 300.50.', $french);

        $this->assertStringContainsString('Leider', SuggestionText::write('de', 'Loft', $in, $out, 2, null, null));
        $this->assertStringContainsString('available from', SuggestionText::write('ja', 'Loft', $in, $out, 2, null, null));
    }
}
