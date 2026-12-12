<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A plain, courteous suggestion of another listing, ready for a person to put
 * in a reply, in the account's language: the listing, the dates, the party,
 * the price if wanted, and the booking link.
 *
 * Written from fixed sentences, not by a model: it is offered the moment the
 * dialog opens and must say exactly what was found. The composer can
 * translate it into the guest's language before it is sent; nothing here
 * sends it. Languages without sentences here get English.
 */
final class SuggestionText
{
    /**
     * @var array<string, array<string, string>>
     */
    private const SENTENCES = [
        'en' => [
            'unavailable' => 'Unfortunately the place you asked about isn’t available for your dates, but I have another option for you: ',
            'another' => 'Here is another option for your dates: ',
            'offer' => '%1$s is available from %2$s to %3$s for %4$s.',
            'price' => ' The total for %1$s comes to about %2$s.',
            'link' => ' You can see it and book here: %s',
            'no_link' => ' I can send you the booking link if you’d like.',
            'close' => "\nLet me know if you have any questions.",
            'guest' => '1 guest', 'guests' => '%d guests', 'night' => '1 night', 'nights' => '%d nights',
        ],
        'fr' => [
            'unavailable' => 'Malheureusement, le logement demandé n’est pas disponible à vos dates, mais j’ai une autre proposition : ',
            'another' => 'Voici une autre option pour vos dates : ',
            'offer' => '%1$s est disponible du %2$s au %3$s pour %4$s.',
            'price' => ' Le total pour %1$s est d’environ %2$s.',
            'link' => ' Vous pouvez le voir et réserver ici : %s',
            'no_link' => ' Je peux vous envoyer le lien de réservation si vous le souhaitez.',
            'close' => "\nN’hésitez pas si vous avez des questions.",
            'guest' => '1 voyageur', 'guests' => '%d voyageurs', 'night' => '1 nuit', 'nights' => '%d nuits',
        ],
        'es' => [
            'unavailable' => 'Lamentablemente, el alojamiento que solicitó no está disponible en sus fechas, pero tengo otra opción: ',
            'another' => 'Le propongo otra opción para sus fechas: ',
            'offer' => '%1$s está disponible del %2$s al %3$s para %4$s.',
            'price' => ' El total por %1$s es de aproximadamente %2$s.',
            'link' => ' Puede verlo y reservarlo aquí: %s',
            'no_link' => ' Puedo enviarle el enlace de reserva si lo desea.',
            'close' => "\nSi tiene alguna pregunta, estoy a su disposición.",
            'guest' => '1 huésped', 'guests' => '%d huéspedes', 'night' => '1 noche', 'nights' => '%d noches',
        ],
        'de' => [
            'unavailable' => 'Leider ist die angefragte Unterkunft zu Ihren Daten nicht verfügbar, aber ich habe eine Alternative: ',
            'another' => 'Hier ist eine weitere Möglichkeit für Ihre Daten: ',
            'offer' => '%1$s ist vom %2$s bis %3$s für %4$s frei.',
            'price' => ' Der Gesamtpreis für %1$s beträgt etwa %2$s.',
            'link' => ' Hier können Sie die Unterkunft ansehen und buchen: %s',
            'no_link' => ' Gerne sende ich Ihnen den Buchungslink.',
            'close' => "\nBei Fragen melden Sie sich gerne.",
            'guest' => '1 Gast', 'guests' => '%d Gäste', 'night' => '1 Nacht', 'nights' => '%d Nächte',
        ],
        'it' => [
            'unavailable' => 'Purtroppo l’alloggio richiesto non è disponibile nelle sue date, ma ho un’altra proposta: ',
            'another' => 'Ecco un’altra opzione per le sue date: ',
            'offer' => '%1$s è disponibile dal %2$s al %3$s per %4$s.',
            'price' => ' Il totale per %1$s è di circa %2$s.',
            'link' => ' Può vederlo e prenotarlo qui: %s',
            'no_link' => ' Se vuole, le invio il link per prenotare.',
            'close' => "\nPer qualsiasi domanda sono a disposizione.",
            'guest' => '1 ospite', 'guests' => '%d ospiti', 'night' => '1 notte', 'nights' => '%d notti',
        ],
        'pt' => [
            'unavailable' => 'Infelizmente, o alojamento que pediu não está disponível nas suas datas, mas tenho outra opção: ',
            'another' => 'Aqui está outra opção para as suas datas: ',
            'offer' => '%1$s está disponível de %2$s a %3$s para %4$s.',
            'price' => ' O total para %1$s fica em cerca de %2$s.',
            'link' => ' Pode vê-lo e reservar aqui: %s',
            'no_link' => ' Posso enviar-lhe o link de reserva, se quiser.',
            'close' => "\nSe tiver alguma dúvida, estou à disposição.",
            'guest' => '1 hóspede', 'guests' => '%d hóspedes', 'night' => '1 noite', 'nights' => '%d noites',
        ],
        'nl' => [
            'unavailable' => 'Helaas is de gevraagde accommodatie niet beschikbaar op uw data, maar ik heb een alternatief: ',
            'another' => 'Hier is nog een optie voor uw data: ',
            'offer' => '%1$s is beschikbaar van %2$s tot %3$s voor %4$s.',
            'price' => ' Het totaal voor %1$s is ongeveer %2$s.',
            'link' => ' U kunt het hier bekijken en boeken: %s',
            'no_link' => ' Ik kan u de boekingslink sturen als u wilt.',
            'close' => "\nLaat het gerust weten als u vragen heeft.",
            'guest' => '1 gast', 'guests' => '%d gasten', 'night' => '1 nacht', 'nights' => '%d nachten',
        ],
    ];

    public static function write(
        string $language,
        string $title,
        CarbonImmutable $checkIn,
        CarbonImmutable $checkOut,
        int $guests,
        ?Money $total,
        ?string $url,
        bool $requestedUnavailable = true,
    ): string {
        $language = array_key_exists($language, self::SENTENCES) ? $language : 'en';
        $say = self::SENTENCES[$language];
        $nights = (int) $checkIn->startOfDay()->diffInDays($checkOut->startOfDay());

        $text = ($requestedUnavailable ? $say['unavailable'] : $say['another']).sprintf(
            $say['offer'],
            $title,
            self::day($checkIn, $language),
            self::day($checkOut, $language),
            $guests === 1 ? $say['guest'] : sprintf($say['guests'], $guests),
        );

        if ($total !== null) {
            $text .= sprintf($say['price'], $nights === 1 ? $say['night'] : sprintf($say['nights'], $nights), self::money($total));
        }

        $text .= $url === null ? $say['no_link'] : sprintf($say['link'], $url);

        return $text.$say['close'];
    }

    /** The languages with their own sentences. @return list<string> */
    public static function languages(): array
    {
        return array_keys(self::SENTENCES);
    }

    private static function day(CarbonImmutable $date, string $language): string
    {
        return $date->locale($language)->isoFormat('LL');
    }

    /** "EUR 1,240" or "EUR 1,240.50": the code, so it reads the same in every language. */
    private static function money(Money $money): string
    {
        $exponent = Money::exponent($money->currency);
        $whole = $exponent === 0 || $money->minorUnits % (10 ** $exponent) === 0;

        return $money->currency.' '.number_format((float) $money->toDecimal(), $whole ? 0 : $exponent);
    }
}
