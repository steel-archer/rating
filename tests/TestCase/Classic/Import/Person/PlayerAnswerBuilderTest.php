<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Person;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerDecisionDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Enum\PlayerDecisionReason;
use App\Classic\Import\Person\PlayerAnswerBuilder;
use App\Classic\Import\Text\ImportTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlayerAnswerBuilderTest extends TestCase
{
    public function testEveryWrittenNameGetsARow(): void
    {
        $decision = new PlayerDecisionDTO(
            PlayerDecisionReason::NearSource,
            'Павлюк Сергій',
            ['Павлюк Сергій', 'Павлюк Сергй'],
            ['А'],
            [],
        );
        $name = new PersonNameDTO('Павлюк', 'Сергій', null);
        $existing = new ExistingPlayerDTO(7, new PersonNameDTO('Павлюк', 'Сергій', 'Петрович'));
        $builder = $this->createBuilder();

        self::assertEquals(
            [
                new PlayerMappingDTO('Павлюк Сергій', null, null, $name),
                new PlayerMappingDTO('Павлюк Сергй', null, null, $name),
            ],
            $builder->withName($decision, $name),
        );
        self::assertEquals(
            [
                new PlayerMappingDTO('Павлюк Сергій', null, 7, null),
                new PlayerMappingDTO('Павлюк Сергй', null, 7, null),
            ],
            $builder->sameAsExisting($decision, $existing, null),
        );
        self::assertEquals(
            [
                new PlayerMappingDTO('Павлюк Сергій', null, 7, $name),
                new PlayerMappingDTO('Павлюк Сергй', null, 7, $name),
            ],
            $builder->sameAsExisting($decision, $existing, $name),
        );
        self::assertEquals(
            [
                new PlayerMappingDTO('Павлюк Сергій', null, null, null),
                new PlayerMappingDTO('Павлюк Сергй', null, null, null),
            ],
            $builder->differentPeople($decision),
        );
    }

    public function testThePatronymicIsTakenFromTheOtherNameWhenTheChosenHasNone(): void
    {
        $builder = $this->createBuilder();
        $withoutPatronymic = new PersonNameDTO('Папуця', 'Євген', null);
        $withPatronymic = new PersonNameDTO('Папуця', 'Євгеній', 'Олександрович');

        self::assertEquals(
            new PersonNameDTO('Папуця', 'Євген', 'Олександрович'),
            $builder->completeWithPatronymic($withoutPatronymic, [$withPatronymic]),
        );
        self::assertSame(
            $withPatronymic,
            $builder->completeWithPatronymic($withPatronymic, [$withoutPatronymic]),
        );
        self::assertSame(
            $withoutPatronymic,
            $builder->completeWithPatronymic($withoutPatronymic, [new PersonNameDTO('Папуця', 'Євг', null)]),
        );
    }

    public function testSurnameWordAndPatronymic(): void
    {
        $builder = $this->createBuilder();

        self::assertEquals(new PersonNameDTO('Кіт', 'Альбіна', null), $builder->bySurnameWord(['Альбіна', 'Кіт'], 1));
        self::assertEquals(new PersonNameDTO('Леськів', 'Валентина', null), $builder->bySurnameWord(['Леськів', 'Валентина'], 0));
        self::assertEquals(
            new PersonNameDTO('Попович', 'Наталія', 'Валеріївна'),
            $builder->withPatronymic(new PersonNameDTO('Попович', 'Наталія', 'Валерієвна'), 'Валеріївна'),
        );
    }

    #[DataProvider('fullNameProvider')]
    public function testParseFullName(string $text, ?PersonNameDTO $expected): void
    {
        self::assertEquals($expected, $this->createBuilder()->parseFullName($text));
    }

    /**
     * @return iterable<string, array{text: string, expected: ?PersonNameDTO}>
     */
    public static function fullNameProvider(): iterable
    {
        yield 'two words' => ['text' => 'Кіт Альбіна', 'expected' => new PersonNameDTO('Кіт', 'Альбіна', null)];
        yield 'three words' => [
            'text' => '  Іванова   Анна-Марія Петрівна ',
            'expected' => new PersonNameDTO('Іванова', 'Анна-Марія', 'Петрівна'),
        ];
        yield 'one word' => ['text' => 'Кіт', 'expected' => null];
        yield 'four words' => ['text' => 'Кіт Альбіна Іванівна Друга', 'expected' => null];
        yield 'empty' => ['text' => '   ', 'expected' => null];
    }

    private function createBuilder(): PlayerAnswerBuilder
    {
        return new PlayerAnswerBuilder(new ImportTextNormalizer());
    }
}
