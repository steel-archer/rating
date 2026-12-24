<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Text;

use App\Classic\Import\Text\ImportTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImportTextNormalizerTest extends TestCase
{
    #[DataProvider('teamKeyProvider')]
    public function testTeamKey(string $first, string $second, bool $sameKey): void
    {
        $normalizer = new ImportTextNormalizer();

        self::assertSame($sameKey, $normalizer->teamKey($first) === $normalizer->teamKey($second));
    }

    /**
     * @return iterable<string, array{first: string, second: string, sameKey: bool}>
     */
    public static function teamKeyProvider(): iterable
    {
        yield 'case differs' => ['first' => 'Мінус Один', 'second' => 'мінус один', 'sameKey' => true];
        yield 'extra and non-breaking spaces' => [
            'first' => "  Мінус\u{00A0} один ",
            'second' => 'Мінус один',
            'sameKey' => true,
        ];
        yield 'apostrophe kinds' => ['first' => "В'язні", 'second' => 'Вʼязні', 'sameKey' => true];
        yield 'typographic apostrophe' => ['first' => "В'язні", 'second' => 'В’язні', 'sameKey' => true];
        yield 'dash length' => ['first' => 'Каїсса - Дикий Сад', 'second' => 'Каїсса – Дикий Сад', 'sameKey' => true];
        yield 'outer quotes' => ['first' => '"Вʼязні міста ІФ"', 'second' => "В'язні міста ІФ", 'sameKey' => true];
        yield 'space after number sign is not trivial' => [
            'first' => 'Квартира № 29',
            'second' => 'Квартира №29',
            'sameKey' => false,
        ];
        yield 'different words' => ['first' => 'Lorem City', 'second' => 'Lorem United', 'sameKey' => false];
    }

    #[DataProvider('collapseSpacesProvider')]
    public function testCollapseSpaces(string $value, string $expected): void
    {
        self::assertSame($expected, new ImportTextNormalizer()->collapseSpaces($value));
    }

    /**
     * @return iterable<string, array{value: string, expected: string}>
     */
    public static function collapseSpacesProvider(): iterable
    {
        yield 'trims' => ['value' => '  Київ ', 'expected' => 'Київ'];
        yield 'collapses runs and tabs' => ['value' => "Івано-Франківськ \t Київ", 'expected' => 'Івано-Франківськ Київ'];
        yield 'non-breaking space' => ['value' => "Київ\u{00A0}Львів", 'expected' => 'Київ Львів'];
        yield 'empty' => ['value' => '   ', 'expected' => ''];
    }
}
