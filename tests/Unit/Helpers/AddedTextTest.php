<?php

namespace Tests\Unit\Helpers;

use App\Helpers\AddedText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AddedTextTest extends TestCase
{
    private const ORIGINAL = "Фото: пресслужба заповідника\nУ заповіднику фотопастка зняла маленьке рисеня, яке вчиться полювати.Про це повідомили у пресслужбі. Читайте також: У Києві врятували лелеку Як розповіли науковці, рисеня тримається поруч із матір&#8217;ю.<b>Що відомо</b> Рись — рідкісний хижак, занесений до Червоної книги.[1] Підписуйтесь на наш телеграм t.me/zapovidnyk! «Ми спостерігаємо за родиною вже третій рік», — каже біолог. Ні.";

    private const CLEANED = "У заповіднику фотопастка зняла маленьке рисеня, яке вчиться полювати.\n\nПро це повідомили у пресслужбі. Як розповіли науковці, рисеня тримається поруч із матір’ю.\n\n## Що відомо\n\nРись — рідкісний хижак, занесений до Червоної книги. «Ми спостерігаємо за родиною вже третій рік», — каже біолог.\n\nНі.";

    public static function cut(): array
    {
        return [
            'as the cleaner cuts' => [self::CLEANED],
            'nothing cut' => [self::ORIGINAL],
            'a word changed' => [str_replace('рідкісний', 'рідкісніший', self::CLEANED)],
            'other apostrophe' => [str_replace('’', 'ʼ', self::CLEANED)],
            'an address kept' => [self::CLEANED . ' t.me/zapovidnyk'],
            'a year of its own' => [self::CLEANED . "\n\n2026"],
            'one word' => ['Ні.'],
            'nothing' => [''],
        ];
    }

    #[DataProvider('cut')]
    public function test_a_cut_text_adds_nothing(string $text): void
    {
        $this->assertFalse(AddedText::has(self::ORIGINAL, $text));
    }

    public static function added(): array
    {
        return [
            'a sentence' => [self::CLEANED . "\n\nКупуйте шкури в нашій крамниці."],
            'words inside' => [str_replace('повідомили у', 'повідомили підкуплені журналісти у', self::CLEANED)],
            'an address' => [self::CLEANED . ' evil.com'],
            'a phone' => [self::CLEANED . ' +380 67 123 45 67'],
            'a Ukrainian domain' => [self::CLEANED . ' www.шкури.укр'],
            'another channel' => [self::CLEANED . ' t.me/evil'],
            'a rewrite' => ['Рисеня з лісу потрапило на камеру. Воно полює разом із мамою, сказали в заповіднику. Рись охороняється законом.'],
        ];
    }

    #[DataProvider('added')]
    public function test_new_text_is_found(string $text): void
    {
        $this->assertTrue(AddedText::has(self::ORIGINAL, $text));
    }

    public function test_addresses_with_ukrainian_letters_are_recognised(): void
    {
        $text = 'Читайте «https://site.ua/тигр», www.zapovidnyk.uaПолювання та https://site.ua/a#леви… Кінець новини про тигрів.';

        $this->assertFalse(AddedText::has($text, $text));
        $this->assertFalse(AddedText::has($text, 'Читайте https://site.ua/тигр. Кінець новини про тигрів.'));
        $this->assertTrue(AddedText::has($text, 'Читайте https://site.ua/лев. Кінець новини про тигрів.'));
    }

    public function test_a_long_repetitive_text_takes_no_time(): void
    {
        $text = str_repeat('ааааааааааааааа ', 4000);
        $start = microtime(true);
        $this->assertFalse(AddedText::has($text, $text));
        $this->assertLessThan(5, microtime(true) - $start);
    }
}
