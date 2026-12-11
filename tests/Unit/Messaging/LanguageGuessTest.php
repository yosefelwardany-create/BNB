<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use App\Domain\Messaging\Support\LanguageGuess;
use App\Domain\Messaging\Support\Languages;
use PHPUnit\Framework\TestCase;

/**
 * What the inbox settles without a model: plain English for an English
 * account, and messages with no words in them. Anything it is unsure of goes
 * to the model, so the cases that matter are the ones it must not call
 * English.
 */
class LanguageGuessTest extends TestCase
{
    public function test_plain_english_is_recognised(): void
    {
        foreach ([
            'Hi there, thanks for having us. What time can we check in tomorrow?',
            'Can we leave our bags at the flat before check-in?',
            'Thank you so much!',
            'Ok thanks',
            'Perfect, see you soon',
            "We're running late, we'll be there at 9pm.",
        ] as $text) {
            $this->assertTrue(LanguageGuess::isPlainly($text, 'en'), $text);
        }
    }

    public function test_other_languages_are_never_called_english(): void
    {
        foreach ([
            'Olá! A casa tem estacionamento? Chegamos às 15h.',
            'Olá! Thank you so much pela casa, estava ótima.',
            'Is het mogelijk om eerder in te checken?',
            'Wir kommen um 15 Uhr an, ist das ok?',
            'Bonjour, est-ce que nous pouvons arriver plus tôt ?',
            'Hola, ¿a qué hora es el check-in?',
            'Ciao, a che ora possiamo fare il check-in?',
            'Здравствуйте, есть ли парковка?',
            '駐車場はありますか？',
        ] as $text) {
            $this->assertFalse(LanguageGuess::isPlainly($text, 'en'), $text);
        }
    }

    public function test_only_english_is_judged_without_a_model(): void
    {
        $this->assertFalse(LanguageGuess::isPlainly('Bonjour, merci beaucoup pour tout', 'fr'));
        $this->assertFalse(LanguageGuess::isPlainly('Thank you so much for everything!', 'fr'));
    }

    public function test_a_message_with_no_words_has_nothing_to_translate(): void
    {
        $this->assertTrue(LanguageGuess::hasNoWords('👍 15:00 https://example.com/map'));
        $this->assertTrue(LanguageGuess::hasNoWords('?!'));
        $this->assertFalse(LanguageGuess::hasNoWords('Obrigado 👍'));
    }

    public function test_languages_are_compared_by_their_primary_code(): void
    {
        $this->assertSame('pt', Languages::normalise('pt-BR'));
        $this->assertSame('en', Languages::normalise('en_CA'));
        $this->assertSame('no', Languages::normalise('nb'));
        $this->assertNull(Languages::normalise('not a language'));
        $this->assertSame('Portuguese', Languages::name('pt'));
        $this->assertSame('Basque', Languages::name('eu', 'Basque'));
        $this->assertSame('EU', Languages::name('eu'));
    }
}
