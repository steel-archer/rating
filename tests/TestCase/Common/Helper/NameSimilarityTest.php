<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Helper;

use App\Common\Helper\NameSimilarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameSimilarityTest extends TestCase
{
    #[DataProvider('similarityProvider')]
    public function testIsSimilar(string $first, string $second, bool $expected): void
    {
        static::assertSame($expected, NameSimilarity::isSimilar($first, $second));
        static::assertSame($expected, NameSimilarity::isSimilar($second, $first));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function similarityProvider(): iterable
    {
        yield 'identical' => ['Сергій', 'Сергій', true];
        yield 'case is ignored' => ['сергій', 'СЕРГІЙ', true];
        yield 'two edits in a six letter name' => ['Сергї', 'Сергій', true];
        yield 'one replaced letter' => ['Шевлякоф', 'Шевляков', true];
        yield 'apostrophe and hyphen are ignored' => ['Дзюбʼяк', 'Дзюбяк', true];
        yield 'different names' => ['Сергій', 'Олександр', false];
        yield 'too many edits' => ['Андрій', 'Андрюхін', false];
        yield 'short names must match exactly' => ['Ян', 'Іл', false];
        yield 'empty value is not similar to a name' => ['', 'Сергій', false];
    }

    public function testDistanceCountsEditsInUnicodeLetters(): void
    {
        static::assertSame(0, NameSimilarity::distance('Ґанна', 'ґанна'));
        static::assertSame(1, NameSimilarity::distance('Ґанна', 'Ганна'));
        static::assertSame(2, NameSimilarity::distance('Сергї', 'Сергій'));
        static::assertSame(6, NameSimilarity::distance('', 'Сергій'));
    }
}
