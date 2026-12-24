<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Person;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\Enum\NameOrderConfidence;
use App\Classic\Import\Person\NameOrderResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameOrderResolverTest extends TestCase
{
    /**
     * @param list<string>        $names
     * @param list<PersonNameDTO> $knownPeople
     * @param array<string, array{0: ?string, 1: ?string, 2: ?string, 3: NameOrderConfidence}> $expected
     *     name => [last name, first name, patronymic, confidence]
     */
    #[DataProvider('resolveProvider')]
    public function testResolve(array $names, array $knownPeople, array $expected): void
    {
        $results = new NameOrderResolver()->resolve($names, $knownPeople);

        self::assertCount(count($expected), $results);
        foreach ($expected as $name => [$lastName, $firstName, $patronymic, $confidence]) {
            self::assertArrayHasKey($name, $results);
            $result = $results[$name];
            self::assertSame($confidence, $result->confidence, $name);
            self::assertSame($lastName, $result->name?->lastName, $name);
            self::assertSame($firstName, $result->name?->firstName, $name);
            self::assertSame($patronymic, $result->name?->patronymic, $name);
        }
    }

    /**
     * @return iterable<string, array{names: list<string>, knownPeople: list<PersonNameDTO>, expected: array<string, array<int, mixed>>}>
     */
    public static function resolveProvider(): iterable
    {
        yield 'a patronymic at the end means "last first patronymic"' => [
            'names' => ['Захарченко Костянтин Андрійович', 'Литвиненко Анастасія Юріївна'],
            'knownPeople' => [],
            'expected' => [
                'Захарченко Костянтин Андрійович' => ['Захарченко', 'Костянтин', 'Андрійович', NameOrderConfidence::Certain],
                'Литвиненко Анастасія Юріївна' => ['Литвиненко', 'Анастасія', 'Юріївна', NameOrderConfidence::Certain],
            ],
        ];

        yield 'a patronymic in the middle means "first patronymic last"' => [
            'names' => ['Антон Олександрович Куперман'],
            'knownPeople' => [],
            'expected' => [
                'Антон Олександрович Куперман' => ['Куперман', 'Антон', 'Олександрович', NameOrderConfidence::Certain],
            ],
        ];

        yield 'russian style patronymic endings are recognised' => [
            'names' => ['Болотова Єлизавета Генадієвна', 'Попович Наталія Валерієвна'],
            'knownPeople' => [],
            'expected' => [
                'Болотова Єлизавета Генадієвна' => ['Болотова', 'Єлизавета', 'Генадієвна', NameOrderConfidence::Certain],
                'Попович Наталія Валерієвна' => ['Попович', 'Наталія', 'Валерієвна', NameOrderConfidence::Certain],
            ],
        ];

        yield 'a two-word name is decided by a first name known from a clear name' => [
            'names' => ['Захарченко Костянтин Андрійович', 'Костянтин Петренко', 'Іваненко Костянтин'],
            'knownPeople' => [],
            'expected' => [
                'Захарченко Костянтин Андрійович' => ['Захарченко', 'Костянтин', 'Андрійович', NameOrderConfidence::Certain],
                'Костянтин Петренко' => ['Петренко', 'Костянтин', null, NameOrderConfidence::Certain],
                'Іваненко Костянтин' => ['Іваненко', 'Костянтин', null, NameOrderConfidence::Certain],
            ],
        ];

        yield 'knowledge spreads from resolved two-word names to the others' => [
            'names' => ['Іванов Петро Сергійович', 'Петро Коваленко', 'Коваленко Тарас'],
            'knownPeople' => [],
            'expected' => [
                'Іванов Петро Сергійович' => ['Іванов', 'Петро', 'Сергійович', NameOrderConfidence::Certain],
                'Петро Коваленко' => ['Коваленко', 'Петро', null, NameOrderConfidence::Certain],
                'Коваленко Тарас' => ['Коваленко', 'Тарас', null, NameOrderConfidence::Certain],
            ],
        ];

        yield 'people from the database are known for sure, case does not matter' => [
            'names' => ['євген ФІЛАТОВ'],
            'knownPeople' => [new PersonNameDTO('Філатов', 'Євген', 'Сергійович')],
            'expected' => [
                'євген ФІЛАТОВ' => ['ФІЛАТОВ', 'євген', null, NameOrderConfidence::Certain],
            ],
        ];

        yield 'a surname ending is only a guess' => [
            'names' => ['Айдер Усеінов'],
            'knownPeople' => [],
            'expected' => [
                'Айдер Усеінов' => ['Усеінов', 'Айдер', null, NameOrderConfidence::Guessed],
            ],
        ];

        yield 'nothing helps: the order stays unresolved' => [
            'names' => ['Альбіна Кіт', 'Валентина Леськів'],
            'knownPeople' => [],
            'expected' => [
                'Альбіна Кіт' => [null, null, null, NameOrderConfidence::Unresolved],
                'Валентина Леськів' => [null, null, null, NameOrderConfidence::Unresolved],
            ],
        ];

        yield 'one word, four words and a three-word name without a patronymic are unresolved' => [
            'names' => ['Марко', 'Анна Марія Іванова', 'Іван Іванович Петрович Сидоренко', 'Іван Петрович Сидорович'],
            'knownPeople' => [],
            'expected' => [
                'Марко' => [null, null, null, NameOrderConfidence::Unresolved],
                'Анна Марія Іванова' => [null, null, null, NameOrderConfidence::Unresolved],
                'Іван Іванович Петрович Сидоренко' => [null, null, null, NameOrderConfidence::Unresolved],
                'Іван Петрович Сидорович' => [null, null, null, NameOrderConfidence::Unresolved],
            ],
        ];

        yield 'hyphenated words stay one word' => [
            'names' => ['Самсон Анна-Марія', 'Іванов Петро Сергійович', 'Анна-Марія Іванова'],
            'knownPeople' => [new PersonNameDTO('Іванов', 'Анна-Марія', null)],
            'expected' => [
                'Самсон Анна-Марія' => ['Самсон', 'Анна-Марія', null, NameOrderConfidence::Certain],
                'Іванов Петро Сергійович' => ['Іванов', 'Петро', 'Сергійович', NameOrderConfidence::Certain],
                'Анна-Марія Іванова' => ['Іванова', 'Анна-Марія', null, NameOrderConfidence::Certain],
            ],
        ];

        yield 'the same name given twice is resolved once' => [
            'names' => ['Захарченко Костянтин Андрійович', 'Захарченко Костянтин Андрійович'],
            'knownPeople' => [],
            'expected' => [
                'Захарченко Костянтин Андрійович' => ['Захарченко', 'Костянтин', 'Андрійович', NameOrderConfidence::Certain],
            ],
        ];
    }
}
