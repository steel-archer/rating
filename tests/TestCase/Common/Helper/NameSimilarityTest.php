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
        yield 'apostrophe and hyphen are ignored' => ["Дзюб'як", 'Дзюбяк', true];
        yield 'different names' => ['Сергій', 'Олександр', false];
        yield 'too many edits' => ['Андрій', 'Андрюхін', false];
        yield 'short names must match exactly' => ['Ян', 'Іл', false];
        yield 'empty value is not similar to a name' => ['', 'Сергій', false];
        yield 'names differing in length by the tolerance are still similar' => ['Шевчен', 'Шевченко', true];
        yield 'a very long value is not similar to a name' => ['Ко' . str_repeat('а', 253), 'Коваль', false];
        yield 'two very long equal values are similar' => [str_repeat('а', 255), str_repeat('а', 255), true];
    }

    /**
     * The length check in isSimilar() only speeds things up: the answer must be the one the full distance gives.
     */
    public function testIsSimilarMatchesTheDistanceAgainstTheTolerance(): void
    {
        $names = ['', 'Ян', 'Іл', 'Сергій', 'Сергї', 'Сергей', 'Олександр', 'Александр', 'Дмитро', 'Дима', 'Андрюхін', 'Андрій', "Дзюб'як", 'Дзюбяк', 'Шевчен', 'Шевченко'];

        foreach ($names as $first) {
            foreach ($names as $second) {
                $letters = static fn(string $value): int => mb_strlen(preg_replace('/[^\p{L}]/u', '', $value) ?? '');
                $tolerance = min(2, intdiv(max($letters($first), $letters($second)), 3));

                static::assertSame(
                    NameSimilarity::distance($first, $second) <= $tolerance,
                    NameSimilarity::isSimilar($first, $second),
                    sprintf('"%s" and "%s"', $first, $second),
                );
            }
        }
    }

    public function testDistanceCountsEditsInUnicodeLetters(): void
    {
        static::assertSame(0, NameSimilarity::distance('Ґанна', 'ґанна'));
        static::assertSame(1, NameSimilarity::distance('Ґанна', 'Ганна'));
        static::assertSame(2, NameSimilarity::distance('Сергї', 'Сергій'));
        static::assertSame(6, NameSimilarity::distance('', 'Сергій'));
    }
}
