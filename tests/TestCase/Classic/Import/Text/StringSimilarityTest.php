<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Text;

use App\Classic\Import\Text\StringSimilarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StringSimilarityTest extends TestCase
{
    #[DataProvider('ratioProvider')]
    public function testRatio(string $first, string $second, float $expected): void
    {
        self::assertEqualsWithDelta($expected, new StringSimilarity()->ratio($first, $second), 0.001);
    }

    /**
     * @return iterable<string, array{first: string, second: string, expected: float}>
     */
    public static function ratioProvider(): iterable
    {
        yield 'identical' => ['first' => 'Мінус один', 'second' => 'Мінус один', 'expected' => 1.0];
        yield 'both empty' => ['first' => '', 'second' => '', 'expected' => 1.0];
        yield 'one empty' => ['first' => 'Київ', 'second' => '', 'expected' => 0.0];
        yield 'nothing in common' => ['first' => 'абв', 'second' => 'жзи', 'expected' => 0.0];
        yield 'counts characters, not bytes' => ['first' => 'абв', 'second' => 'абг', 'expected' => 2 * 2 / 6];
        yield 'one character apart' => ['first' => 'квартира № 29', 'second' => 'квартира №29', 'expected' => 2 * 12 / 25];
    }

    public function testSimilarNamesAreAboveTheTeamThreshold(): void
    {
        $similarity = new StringSimilarity();

        self::assertGreaterThanOrEqual(0.72, $similarity->ratio('команда номер 2', 'команда №2'));
        self::assertLessThan(0.72, $similarity->ratio('мінус один', 'західний полюс'));
    }
}
