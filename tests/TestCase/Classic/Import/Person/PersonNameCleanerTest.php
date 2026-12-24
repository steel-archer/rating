<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Person;

use App\Classic\Import\Person\PersonNameCleaner;
use App\Classic\Import\Text\ImportTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersonNameCleanerTest extends TestCase
{
    #[DataProvider('cleanProvider')]
    public function testClean(string $raw, string $expectedName, ?int $expectedRatingId, ?string $expectedNote): void
    {
        $cleaned = new PersonNameCleaner(new ImportTextNormalizer())->clean($raw);

        self::assertSame($expectedName, $cleaned->name);
        self::assertSame($expectedRatingId, $cleaned->ratingId);
        self::assertSame($expectedNote, $cleaned->note);
    }

    /**
     * @return iterable<string, array{raw: string, expectedName: string, expectedRatingId: ?int, expectedNote: ?string}>
     */
    public static function cleanProvider(): iterable
    {
        yield 'a plain name is left as is' => [
            'raw' => 'Іваненко Іван',
            'expectedName' => 'Іваненко Іван',
            'expectedRatingId' => null,
            'expectedNote' => null,
        ];

        yield 'a note in brackets is cut off and kept' => [
            'raw' => 'Темніков Андрій Володимирович (другий капітан)',
            'expectedName' => 'Темніков Андрій Володимирович',
            'expectedRatingId' => null,
            'expectedNote' => 'другий капітан',
        ];

        yield 'a rating id in brackets is found' => [
            'raw' => 'Матюхін Олександр Євгенович (айді 20298)',
            'expectedName' => 'Матюхін Олександр Євгенович',
            'expectedRatingId' => 20298,
            'expectedNote' => 'айді 20298',
        ];

        yield 'a bare number after the name is a rating id' => [
            'raw' => 'Кузнєцов Дмитро Михайлович 16905',
            'expectedName' => 'Кузнєцов Дмитро Михайлович',
            'expectedRatingId' => 16905,
            'expectedNote' => null,
        ];

        yield 'an unclosed bracket cuts the rest of the text' => [
            'raw' => 'Іваненко Іван (капітан',
            'expectedName' => 'Іваненко Іван',
            'expectedRatingId' => null,
            'expectedNote' => 'капітан',
        ];

        yield 'spaces are collapsed' => [
            'raw' => "  Іваненко\u{00A0} Іван  ",
            'expectedName' => 'Іваненко Іван',
            'expectedRatingId' => null,
            'expectedNote' => null,
        ];

        yield 'digits glued to a word are not a rating id' => [
            'raw' => 'Іваненко Іван2',
            'expectedName' => 'Іваненко Іван2',
            'expectedRatingId' => null,
            'expectedNote' => null,
        ];

        yield 'the first rating id wins' => [
            'raw' => 'Іваненко Іван (айді 111) 222',
            'expectedName' => 'Іваненко Іван',
            'expectedRatingId' => 111,
            'expectedNote' => 'айді 111',
        ];
    }
}
