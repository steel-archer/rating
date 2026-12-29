<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Helper;

use App\Common\Helper\LikeEscape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LikeEscapeTest extends TestCase
{
    #[DataProvider('dataProvider')]
    public function testEscape(string $value, string $expected): void
    {
        self::assertSame('%' . $expected . '%', LikeEscape::contains($value));
        self::assertSame($expected . '%', LikeEscape::startsWith($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dataProvider(): iterable
    {
        yield 'plain text' => ['Київ', 'Київ'];
        yield 'wildcards are escaped' => ['50%_\\', '50\\%\\_\\\\'];
        yield 'ascii apostrophe' => ["Кам\u{0027}ян", 'Кам_ян'];
        yield 'modifier letter apostrophe' => ["Кам\u{02BC}ян", 'Кам_ян'];
        yield 'right single quotation mark' => ["Кам\u{2019}ян", 'Кам_ян'];
        yield 'left single quotation mark' => ["Кам\u{2018}ян", 'Кам_ян'];
        yield 'grave accent' => ["Кам\u{0060}ян", 'Кам_ян'];
        yield 'acute accent' => ["Кам\u{00B4}ян", 'Кам_ян'];
        yield 'modifier letter vertical line' => ["Кам\u{02C8}ян", 'Кам_ян'];
        yield 'apostrophe next to an escaped wildcard' => ["_\u{0027}%", '\\__\\%'];
    }
}
