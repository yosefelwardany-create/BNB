<?php

declare(strict_types=1);

namespace App\Support\Money;

use NumberFormatter;
use Throwable;

/**
 * The ISO 4217 currencies in circulation, with a plain English name for each.
 *
 * Used to validate a currency somebody adds to their account and to suggest a
 * name and symbol for it. A list in code rather than a lookup in a library:
 * the set changes once every year or two, and a code that is not on it is a
 * typing mistake far more often than a new currency.
 *
 * A few codes that left circulation recently (BGN, ANG) are kept: an account
 * may still have history in them, and refusing to name them helps nobody.
 */
final class IsoCurrencies
{
    /** @var array<string, string> */
    private const NAMES = [
        'AED' => 'UAE dirham', 'AFN' => 'Afghan afghani', 'ALL' => 'Albanian lek',
        'AMD' => 'Armenian dram', 'ANG' => 'Netherlands Antillean guilder', 'AOA' => 'Angolan kwanza',
        'ARS' => 'Argentine peso', 'AUD' => 'Australian dollar', 'AWG' => 'Aruban florin',
        'AZN' => 'Azerbaijani manat', 'BAM' => 'Bosnia-Herzegovina convertible mark', 'BBD' => 'Barbados dollar',
        'BDT' => 'Bangladeshi taka', 'BGN' => 'Bulgarian lev', 'BHD' => 'Bahraini dinar',
        'BIF' => 'Burundian franc', 'BMD' => 'Bermudian dollar', 'BND' => 'Brunei dollar',
        'BOB' => 'Bolivian boliviano', 'BRL' => 'Brazilian real', 'BSD' => 'Bahamian dollar',
        'BTN' => 'Bhutanese ngultrum', 'BWP' => 'Botswana pula', 'BYN' => 'Belarusian ruble',
        'BZD' => 'Belize dollar', 'CAD' => 'Canadian dollar', 'CDF' => 'Congolese franc',
        'CHF' => 'Swiss franc', 'CLP' => 'Chilean peso', 'CNY' => 'Chinese yuan',
        'COP' => 'Colombian peso', 'CRC' => 'Costa Rican colón', 'CUP' => 'Cuban peso',
        'CVE' => 'Cape Verdean escudo', 'CZK' => 'Czech koruna', 'DJF' => 'Djiboutian franc',
        'DKK' => 'Danish krone', 'DOP' => 'Dominican peso', 'DZD' => 'Algerian dinar',
        'EGP' => 'Egyptian pound', 'ERN' => 'Eritrean nakfa', 'ETB' => 'Ethiopian birr',
        'EUR' => 'Euro', 'FJD' => 'Fijian dollar', 'FKP' => 'Falkland Islands pound',
        'GBP' => 'British pound', 'GEL' => 'Georgian lari', 'GHS' => 'Ghanaian cedi',
        'GIP' => 'Gibraltar pound', 'GMD' => 'Gambian dalasi', 'GNF' => 'Guinean franc',
        'GTQ' => 'Guatemalan quetzal', 'GYD' => 'Guyanese dollar', 'HKD' => 'Hong Kong dollar',
        'HNL' => 'Honduran lempira', 'HTG' => 'Haitian gourde', 'HUF' => 'Hungarian forint',
        'IDR' => 'Indonesian rupiah', 'ILS' => 'Israeli new shekel', 'INR' => 'Indian rupee',
        'IQD' => 'Iraqi dinar', 'IRR' => 'Iranian rial', 'ISK' => 'Icelandic króna',
        'JMD' => 'Jamaican dollar', 'JOD' => 'Jordanian dinar', 'JPY' => 'Japanese yen',
        'KES' => 'Kenyan shilling', 'KGS' => 'Kyrgyzstani som', 'KHR' => 'Cambodian riel',
        'KMF' => 'Comorian franc', 'KPW' => 'North Korean won', 'KRW' => 'South Korean won',
        'KWD' => 'Kuwaiti dinar', 'KYD' => 'Cayman Islands dollar', 'KZT' => 'Kazakhstani tenge',
        'LAK' => 'Lao kip', 'LBP' => 'Lebanese pound', 'LKR' => 'Sri Lankan rupee',
        'LRD' => 'Liberian dollar', 'LSL' => 'Lesotho loti', 'LYD' => 'Libyan dinar',
        'MAD' => 'Moroccan dirham', 'MDL' => 'Moldovan leu', 'MGA' => 'Malagasy ariary',
        'MKD' => 'Macedonian denar', 'MMK' => 'Myanmar kyat', 'MNT' => 'Mongolian tögrög',
        'MOP' => 'Macanese pataca', 'MRU' => 'Mauritanian ouguiya', 'MUR' => 'Mauritian rupee',
        'MVR' => 'Maldivian rufiyaa', 'MWK' => 'Malawian kwacha', 'MXN' => 'Mexican peso',
        'MYR' => 'Malaysian ringgit', 'MZN' => 'Mozambican metical', 'NAD' => 'Namibian dollar',
        'NGN' => 'Nigerian naira', 'NIO' => 'Nicaraguan córdoba', 'NOK' => 'Norwegian krone',
        'NPR' => 'Nepalese rupee', 'NZD' => 'New Zealand dollar', 'OMR' => 'Omani rial',
        'PAB' => 'Panamanian balboa', 'PEN' => 'Peruvian sol', 'PGK' => 'Papua New Guinean kina',
        'PHP' => 'Philippine peso', 'PKR' => 'Pakistani rupee', 'PLN' => 'Polish złoty',
        'PYG' => 'Paraguayan guaraní', 'QAR' => 'Qatari riyal', 'RON' => 'Romanian leu',
        'RSD' => 'Serbian dinar', 'RUB' => 'Russian ruble', 'RWF' => 'Rwandan franc',
        'SAR' => 'Saudi riyal', 'SBD' => 'Solomon Islands dollar', 'SCR' => 'Seychellois rupee',
        'SDG' => 'Sudanese pound', 'SEK' => 'Swedish krona', 'SGD' => 'Singapore dollar',
        'SHP' => 'Saint Helena pound', 'SLE' => 'Sierra Leonean leone', 'SOS' => 'Somali shilling',
        'SRD' => 'Surinamese dollar', 'SSP' => 'South Sudanese pound', 'STN' => 'São Tomé and Príncipe dobra',
        'SVC' => 'Salvadoran colón', 'SYP' => 'Syrian pound', 'SZL' => 'Swazi lilangeni',
        'THB' => 'Thai baht', 'TJS' => 'Tajikistani somoni', 'TMT' => 'Turkmenistani manat',
        'TND' => 'Tunisian dinar', 'TOP' => 'Tongan paʻanga', 'TRY' => 'Turkish lira',
        'TTD' => 'Trinidad and Tobago dollar', 'TWD' => 'New Taiwan dollar', 'TZS' => 'Tanzanian shilling',
        'UAH' => 'Ukrainian hryvnia', 'UGX' => 'Ugandan shilling', 'USD' => 'US dollar',
        'UYU' => 'Uruguayan peso', 'UZS' => 'Uzbekistani som', 'VED' => 'Venezuelan digital bolívar',
        'VES' => 'Venezuelan bolívar', 'VND' => 'Vietnamese đồng', 'VUV' => 'Vanuatu vatu',
        'WST' => 'Samoan tālā', 'XAF' => 'Central African CFA franc', 'XCD' => 'East Caribbean dollar',
        'XCG' => 'Caribbean guilder', 'XOF' => 'West African CFA franc', 'XPF' => 'CFP franc',
        'YER' => 'Yemeni rial', 'ZAR' => 'South African rand', 'ZMW' => 'Zambian kwacha',
        'ZWG' => 'Zimbabwe gold',
    ];

    public static function isValid(string $code): bool
    {
        return isset(self::NAMES[strtoupper(trim($code))]);
    }

    public static function name(string $code): string
    {
        $code = strtoupper(trim($code));

        return self::NAMES[$code] ?? $code;
    }

    /**
     * The symbol the screens already print for it: the one `formatMoney` gets
     * from the browser for British English, so "US$" here is "US$" there.
     * The code itself where the intl extension has no better answer.
     */
    public static function symbol(string $code): string
    {
        $code = strtoupper(trim($code));

        if (! class_exists(NumberFormatter::class)) {
            return $code;
        }

        try {
            $symbol = (new NumberFormatter('en_GB@currency='.$code, NumberFormatter::CURRENCY))
                ->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        } catch (Throwable) {
            return $code;
        }

        return is_string($symbol) && $symbol !== '' ? $symbol : $code;
    }

    /**
     * Every code with its name, for the form that adds one.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function catalogue(): array
    {
        $list = [];

        foreach (self::NAMES as $code => $name) {
            $list[] = ['code' => $code, 'name' => $name];
        }

        return $list;
    }
}
