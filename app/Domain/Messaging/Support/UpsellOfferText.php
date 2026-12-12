<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A short, friendly offer for the guest's own stay, ready for a person to
 * put in a reply: an extra night next to the stay, a late checkout or an
 * early check-in, with the price, or with a gap for the price when none is
 * set up.
 *
 * Written from fixed sentences, not by a model, so it says exactly what was
 * found. Languages without sentences here get English. Nothing here sends
 * it, and nothing changes the booking: a person does that when the guest
 * says yes.
 */
final class UpsellOfferText
{
    /** What the offer says where a price is still to be filled in. */
    public const PRICE_GAP = '[price]';

    /**
     * @var array<string, array<string, string>>
     */
    private const SENTENCES = [
        'en' => [
            'hello' => 'Hi %s, ', 'hello_anon' => 'Hi, ',
            'one' => 'the night of %s', 'two' => 'the nights of %s and %s',
            'before' => 'good news: the place is still free for %1$s, just before your arrival, so you could arrive a day early.',
            'after' => 'good news: the place is still free for %1$s, right after your stay, so you could stay a little longer.',
            'night_price' => ' The price would be %1$s in total.',
            'discount' => ' That is %1$d%% off our usual rate.',
            'late' => 'nobody is arriving after you on %1$s, so we can offer you a late checkout (checkout is usually at %2$s) for %3$s.',
            'early' => 'the place is free the night before you arrive, so we can offer you an early check-in on %1$s (check-in is usually from %2$s) for %3$s.',
            'ask' => "\nWould you like me to arrange it?",
        ],
        'fr' => [
            'hello' => 'Bonjour %s, ', 'hello_anon' => 'Bonjour, ',
            'one' => 'la nuit du %s', 'two' => 'les nuits du %s et du %s',
            'before' => 'bonne nouvelle : le logement est encore libre pour %1$s, juste avant votre arrivée ; vous pourriez donc arriver un jour plus tôt.',
            'after' => 'bonne nouvelle : le logement est encore libre pour %1$s, juste après votre séjour ; vous pourriez donc rester un peu plus longtemps.',
            'night_price' => ' Le prix serait de %1$s au total.',
            'discount' => ' C’est %1$d %% de moins que notre tarif habituel.',
            'late' => 'personne n’arrive après vous le %1$s : nous pouvons donc vous proposer un départ tardif (le départ est habituellement à %2$s) pour %3$s.',
            'early' => 'le logement est libre la nuit précédant votre arrivée : nous pouvons donc vous proposer une arrivée anticipée le %1$s (l’arrivée est habituellement à partir de %2$s) pour %3$s.',
            'ask' => "\nSouhaitez-vous que je m’en occupe ?",
        ],
        'es' => [
            'hello' => 'Hola %s: ', 'hello_anon' => 'Hola: ',
            'one' => 'la noche del %s', 'two' => 'las noches del %s y del %s',
            'before' => 'buenas noticias: el alojamiento sigue libre para %1$s, justo antes de su llegada, así que podría llegar un día antes.',
            'after' => 'buenas noticias: el alojamiento sigue libre para %1$s, justo después de su estancia, así que podría quedarse un poco más.',
            'night_price' => ' El precio sería de %1$s en total.',
            'discount' => ' Es un %1$d %% menos que nuestra tarifa habitual.',
            'late' => 'nadie llega después de usted el %1$s, así que podemos ofrecerle una salida tardía (la salida suele ser a las %2$s) por %3$s.',
            'early' => 'el alojamiento está libre la noche anterior a su llegada, así que podemos ofrecerle una entrada anticipada el %1$s (la entrada suele ser a partir de las %2$s) por %3$s.',
            'ask' => "\n¿Quiere que lo organice?",
        ],
        'de' => [
            'hello' => 'Hallo %s, ', 'hello_anon' => 'Hallo, ',
            'one' => 'die Nacht von %s', 'two' => 'die Nächte von %s und %s',
            'before' => 'gute Nachricht: Die Unterkunft ist für %1$s, direkt vor Ihrer Anreise, noch frei – Sie könnten also einen Tag früher anreisen.',
            'after' => 'gute Nachricht: Die Unterkunft ist für %1$s, direkt nach Ihrem Aufenthalt, noch frei – Sie könnten also etwas länger bleiben.',
            'night_price' => ' Der Preis läge bei insgesamt %1$s.',
            'discount' => ' Das sind %1$d %% weniger als unser üblicher Preis.',
            'late' => 'am %1$s reist nach Ihnen niemand an, daher können wir Ihnen einen späten Check-out (sonst um %2$s) für %3$s anbieten.',
            'early' => 'die Unterkunft ist in der Nacht vor Ihrer Anreise frei, daher können wir Ihnen am %1$s einen frühen Check-in (sonst ab %2$s) für %3$s anbieten.',
            'ask' => "\nSoll ich das für Sie einrichten?",
        ],
        'it' => [
            'hello' => 'Ciao %s, ', 'hello_anon' => 'Salve, ',
            'one' => 'la notte del %s', 'two' => 'le notti del %s e del %s',
            'before' => 'buone notizie: l’alloggio è ancora libero per %1$s, subito prima del suo arrivo, quindi potrebbe arrivare un giorno prima.',
            'after' => 'buone notizie: l’alloggio è ancora libero per %1$s, subito dopo il suo soggiorno, quindi potrebbe fermarsi un po’ di più.',
            'night_price' => ' Il prezzo sarebbe di %1$s in totale.',
            'discount' => ' È il %1$d%% in meno della nostra tariffa abituale.',
            'late' => 'il %1$s nessuno arriva dopo di lei, quindi possiamo offrirle un check-out posticipato (di solito è alle %2$s) a %3$s.',
            'early' => 'l’alloggio è libero la notte prima del suo arrivo, quindi possiamo offrirle un check-in anticipato il %1$s (di solito è dalle %2$s) a %3$s.',
            'ask' => "\nVuole che lo organizzi?",
        ],
        'pt' => [
            'hello' => 'Olá %s, ', 'hello_anon' => 'Olá, ',
            'one' => 'a noite de %s', 'two' => 'as noites de %s e %s',
            'before' => 'boas notícias: o alojamento ainda está livre para %1$s, mesmo antes da sua chegada, por isso poderia chegar um dia mais cedo.',
            'after' => 'boas notícias: o alojamento ainda está livre para %1$s, logo a seguir à sua estadia, por isso poderia ficar um pouco mais.',
            'night_price' => ' O preço seria de %1$s no total.',
            'discount' => ' São %1$d%% abaixo da nossa tarifa habitual.',
            'late' => 'ninguém chega depois de si em %1$s, por isso podemos oferecer-lhe um check-out tardio (normalmente às %2$s) por %3$s.',
            'early' => 'o alojamento está livre na noite antes da sua chegada, por isso podemos oferecer-lhe um check-in antecipado em %1$s (normalmente a partir das %2$s) por %3$s.',
            'ask' => "\nQuer que trate disso?",
        ],
        'nl' => [
            'hello' => 'Hallo %s, ', 'hello_anon' => 'Hallo, ',
            'one' => 'de nacht van %s', 'two' => 'de nachten van %s en %s',
            'before' => 'goed nieuws: de accommodatie is nog vrij voor %1$s, vlak voor uw aankomst, dus u zou een dag eerder kunnen komen.',
            'after' => 'goed nieuws: de accommodatie is nog vrij voor %1$s, direct na uw verblijf, dus u zou wat langer kunnen blijven.',
            'night_price' => ' De prijs zou in totaal %1$s zijn.',
            'discount' => ' Dat is %1$d%% minder dan ons gebruikelijke tarief.',
            'late' => 'op %1$s komt er na u niemand aan, dus we kunnen u een late check-out aanbieden (normaal om %2$s) voor %3$s.',
            'early' => 'de accommodatie is vrij de nacht voor uw aankomst, dus we kunnen u op %1$s een vroege check-in aanbieden (normaal vanaf %2$s) voor %3$s.',
            'ask' => "\nZal ik het voor u regelen?",
        ],
    ];

    public static function supports(?string $language): bool
    {
        return $language !== null && array_key_exists($language, self::SENTENCES);
    }

    /** @return list<string> */
    public static function languages(): array
    {
        return array_keys(self::SENTENCES);
    }

    /**
     * @param  list<CarbonImmutable>  $nights  in date order
     */
    public static function extraNight(string $language, ?string $name, string $side, array $nights, Money $total, ?int $discount): string
    {
        $say = self::sentences($language);
        $language = self::supports($language) ? $language : 'en';
        $days = array_map(fn (CarbonImmutable $night): string => self::day($night, $language), $nights);
        $which = count($days) === 1 ? sprintf($say['one'], $days[0]) : sprintf($say['two'], $days[0], $days[1]);

        $text = self::hello($say, $name).sprintf($side === 'before' ? $say['before'] : $say['after'], $which)
            .sprintf($say['night_price'], self::money($total));

        if ($discount !== null && $discount > 0) {
            $text .= sprintf($say['discount'], $discount);
        }

        return $text.$say['ask'];
    }

    public static function time(string $language, ?string $name, string $kind, CarbonImmutable $day, string $usualTime, ?Money $price): string
    {
        $say = self::sentences($language);
        $language = self::supports($language) ? $language : 'en';

        return self::hello($say, $name).sprintf(
            $kind === 'late_checkout' ? $say['late'] : $say['early'],
            self::day($day, $language),
            $usualTime,
            $price === null ? self::PRICE_GAP : self::money($price),
        ).$say['ask'];
    }

    /** @return array<string, string> */
    private static function sentences(string $language): array
    {
        return self::SENTENCES[self::supports($language) ? $language : 'en'];
    }

    /** @param array<string, string> $say */
    private static function hello(array $say, ?string $name): string
    {
        return $name === null ? $say['hello_anon'] : sprintf($say['hello'], $name);
    }

    private static function day(CarbonImmutable $date, string $language): string
    {
        return $date->locale($language)->isoFormat(match ($language) {
            'de' => 'dddd, D. MMMM',
            'es' => 'dddd D [de] MMMM',
            'pt' => 'dddd, D [de] MMMM',
            default => 'dddd D MMMM',
        });
    }

    /** "NZD 112" or "NZD 112.50": the code, so it reads the same in every language. */
    private static function money(Money $money): string
    {
        $exponent = Money::exponent($money->currency);
        $whole = $exponent === 0 || $money->minorUnits % (10 ** $exponent) === 0;

        return $money->currency.' '.number_format((float) $money->toDecimal(), $whole ? 0 : $exponent);
    }
}
