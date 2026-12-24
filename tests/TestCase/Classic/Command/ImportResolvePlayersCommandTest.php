<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Command;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\PlayerMappingReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\FixturesTrait;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\RandomException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ImportResolvePlayersCommandTest extends KernelTestCase
{
    use FixturesTrait;
    use TemporaryDirectoryTrait;

    private const string TOURNAMENTS_YAML = <<<'YAML'
        tournaments:
            -   name: 'Тестовий турнір'
                files:
                    answers_file: answers.csv
                squads_file: squads.csv
        YAML;

    private const string ANSWERS_CSV = "team_no,team,city,tour,question,correct\n1,Мінус один,Київ,1,1,1\n";

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectory();
        parent::tearDown();
    }

    /**
     * @param list<string>          $squadRows rows of the squad file, after the header
     * @param list<string>          $inputs    what the owner types, in order
     * @param array<string, string> $extraFiles
     * @param array<string, mixed>   $options
     *
     * @throws RandomException
     */
    #[DataProvider('dataProvider')]
    public function testDialog(
        array $squadRows,
        array $inputs,
        array $extraFiles,
        array $options,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        self::bootKernel();
        $objects = self::loadFixtures(['Entity/base.yaml']);
        $directory = $this->createTemporaryDirectory();
        $this->writeFiles($directory, [
            'tournaments.yaml' => self::TOURNAMENTS_YAML,
            'answers.csv' => self::ANSWERS_CSV,
            'squads.csv' => "Назва команди,ПІБ капітана,p2,p3\n" . implode("\n", $squadRows) . "\n",
        ] + $extraFiles);

        $tester = new CommandTester(new Application(self::$kernel)->find('app:import:resolve-players'));
        $tester->setInputs($inputs);
        $tester->execute(['directory' => $directory] + $options, ['interactive' => true]);

        self::assertSame($expectedStatus, $tester->getStatusCode(), $tester->getDisplay());
        $afterCallback($tester->getDisplay(), $this->readMappings($directory), $objects);
    }

    /**
     * @return iterable<string, array{
     *     squadRows: list<string>,
     *     inputs: list<string>,
     *     extraFiles: array<string, string>,
     *     options: array<string, mixed>,
     *     expectedStatus: int,
     *     afterCallback: callable,
     * }>
     */
    public static function dataProvider(): iterable
    {
        yield 'the owner tells which word is the last name' => [
            'squadRows' => ['Мінус один,Альбіна Кіт'],
            'inputs' => ['2'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Яке слово є прізвищем?', $display);
                self::assertStringContainsString('Відповідей записано: 1. Пропущено: 0.', $display);
                self::assertCount(1, $mappings);
                self::assertSame('Альбіна Кіт', $mappings[0]->sourceName);
                self::assertNull($mappings[0]->playerId);
                self::assertSame('Кіт', self::nameOf($mappings[0])->lastName);
                self::assertSame('Альбіна', self::nameOf($mappings[0])->firstName);
            },
        ];

        yield 'the word order can be typed when none of the choices fits' => [
            'squadRows' => ['Мінус один,Альбіна Кіт'],
            'inputs' => ['3', 'Кіт Альбіна'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(1, $mappings);
                self::assertSame('Кіт', self::nameOf($mappings[0])->lastName);
            },
        ];

        yield 'a name of three words with no patronymic is typed by the owner' => [
            'squadRows' => ['Мінус один,Анна Марія Іванова'],
            'inputs' => ['Іванова Анна-Марія'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('не зрозуміло, де прізвище', $display);
                self::assertCount(1, $mappings);
                self::assertSame('Іванова', self::nameOf($mappings[0])->lastName);
                self::assertSame('Анна-Марія', self::nameOf($mappings[0])->firstName);
            },
        ];

        yield 'a typed name that is not two or three words is asked again' => [
            'squadRows' => ['Мінус один,Анна Марія Іванова'],
            'inputs' => ['Іванова', 'Іванова Анна-Марія'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Потрібно два слова', $display);
                self::assertCount(1, $mappings);
            },
        ];

        yield 'two spellings of one person: the right one is chosen for both' => [
            'squadRows' => ['Мінус один,Павлюк Сергій,Павлюк Сергй'],
            'inputs' => ['1'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Яке написання правильне?', $display);
                self::assertCount(2, $mappings);
                foreach ($mappings as $mapping) {
                    self::assertNull($mapping->playerId);
                    self::assertSame('Павлюк', self::nameOf($mapping)->lastName);
                    self::assertSame('Сергій', self::nameOf($mapping)->firstName);
                }
                self::assertEqualsCanonicalizing(
                    ['Павлюк Сергій', 'Павлюк Сергй'],
                    array_map(static fn(PlayerMappingDTO $mapping): string => $mapping->sourceName, $mappings),
                );
            },
        ];

        yield 'the second spelling can be the right one' => [
            'squadRows' => ['Мінус один,Павлюк Сергій,Павлюк Сергй'],
            'inputs' => ['2'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(2, $mappings);
                self::assertSame('Сергй', self::nameOf($mappings[0])->firstName);
            },
        ];

        yield 'two spellings that are different people are kept apart and not asked again' => [
            'squadRows' => ['Мінус один,Павлюк Сергій,Павлюк Сергй'],
            'inputs' => ['3'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(2, $mappings);
                foreach ($mappings as $mapping) {
                    self::assertNull($mapping->playerId);
                    self::assertNull($mapping->name);
                }
                self::assertStringContainsString('Відповідей записано: 1', $display);
            },
        ];

        yield 'a name like a database player: it is him, keep the database spelling' => [
            'squadRows' => ['Мінус один,Шевченко Тарас Григорівич'],
            'inputs' => ['1'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings, array $objects): void {
                self::assertStringContainsString('схоже на гравця, який уже є в базі', $display);
                self::assertStringContainsString('Шевченко Тарас Григорович', $display);
                self::assertStringNotContainsString('id ' . $objects['player_shevchenko']->getId(), $display);
                self::assertCount(1, $mappings);
                self::assertSame($objects['player_shevchenko']->getId(), $mappings[0]->playerId);
                self::assertNull($mappings[0]->name);
            },
        ];

        yield 'a name like a database player: it is him, fix the spelling in the database' => [
            'squadRows' => ['Мінус один,Шевченко Тарас Григорівич'],
            'inputs' => ['2'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings, array $objects): void {
                self::assertCount(1, $mappings);
                self::assertSame($objects['player_shevchenko']->getId(), $mappings[0]->playerId);
                self::assertSame('Шевченко', self::nameOf($mappings[0])->lastName);
                self::assertSame('Григорівич', self::nameOf($mappings[0])->patronymic);
            },
        ];

        yield 'a name like a database player: it is another person' => [
            'squadRows' => ['Мінус один,Шевченко Тарас Григорівич'],
            'inputs' => ['3'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(1, $mappings);
                self::assertNull($mappings[0]->playerId);
                self::assertNull($mappings[0]->name);
            },
        ];

        yield 'two spellings of a patronymic: the owner picks one' => [
            'squadRows' => ['Мінус один,Попович Наталія Валерієвна,Попович Наталія Валеріївна'],
            'inputs' => ['2'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('різні написання по батькові', $display);
                self::assertCount(2, $mappings);
                foreach ($mappings as $mapping) {
                    self::assertSame('Попович', self::nameOf($mapping)->lastName);
                    self::assertSame('Валеріївна', self::nameOf($mapping)->patronymic);
                }
            },
        ];

        yield 'the patronymic can be typed' => [
            'squadRows' => ['Мінус один,Попович Наталія Валерієвна,Попович Наталія Валеріївна'],
            'inputs' => ['3', 'Валеріївна-Іванівна'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(2, $mappings);
                self::assertSame('Валеріївна-Іванівна', self::nameOf($mappings[0])->patronymic);
            },
        ];

        yield 'a skipped question stays open and the dialog goes on' => [
            'squadRows' => ['Мінус один,Альбіна Кіт,Валентина Леськів'],
            'inputs' => ['4', '2'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Відповідей записано: 1. Пропущено: 1.', $display);
                self::assertCount(1, $mappings);
                self::assertSame('Валентина Леськів', $mappings[0]->sourceName);
            },
        ];

        yield 'the owner can save and leave, nothing is written for the open question' => [
            'squadRows' => ['Мінус один,Альбіна Кіт'],
            'inputs' => ['5'],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Діалог перервано', $display);
                self::assertSame([], $mappings);
            },
        ];

        yield 'questions answered before are not asked again' => [
            'squadRows' => ['Мінус один,Альбіна Кіт'],
            'inputs' => [],
            'extraFiles' => ['player-mapping.csv' => "source_name,player_id,last_name,first_name\nАльбіна Кіт,new,Кіт,Альбіна\n"],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringNotContainsString('Лишилось питань', $display);
                self::assertStringContainsString('Відповідей записано: 0', $display);
                self::assertCount(1, $mappings);
            },
        ];

        yield 'new answers are added to the old ones' => [
            'squadRows' => ['Мінус один,Альбіна Кіт,Валентина Леськів'],
            'inputs' => ['2'],
            'extraFiles' => ['player-mapping.csv' => "source_name,player_id,last_name,first_name\nВалентина Леськів,new,Леськів,Валентина\n"],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(2, $mappings);
                self::assertEqualsCanonicalizing(
                    ['Валентина Леськів', 'Альбіна Кіт'],
                    array_map(static fn(PlayerMappingDTO $mapping): string => $mapping->sourceName, $mappings),
                );
            },
        ];

        yield 'nothing to ask' => [
            'squadRows' => ['Мінус один,Іваненко Іван Петрович'],
            'inputs' => [],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('Відповідей записано: 0. Пропущено: 0.', $display);
                self::assertSame([], $mappings);
            },
        ];

        yield 'a guessed word order is confirmed' => [
            'squadRows' => ['Мінус один,Айдер Усеінов'],
            'inputs' => ['yes', '1'],
            'extraFiles' => [],
            'options' => ['--check-guessed' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringContainsString('прізвище — Усеінов, ім\'я — Айдер', $display);
                self::assertCount(1, $mappings);
                self::assertSame('Усеінов', self::nameOf($mappings[0])->lastName);
                self::assertSame('Айдер', self::nameOf($mappings[0])->firstName);
            },
        ];

        yield 'a guessed word order is turned around' => [
            'squadRows' => ['Мінус один,Айдер Усеінов'],
            'inputs' => ['yes', '2'],
            'extraFiles' => [],
            'options' => ['--check-guessed' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertCount(1, $mappings);
                self::assertSame('Айдер', self::nameOf($mappings[0])->lastName);
                self::assertSame('Усеінов', self::nameOf($mappings[0])->firstName);
            },
        ];

        yield 'the check of guessed word orders can be declined' => [
            'squadRows' => ['Мінус один,Айдер Усеінов'],
            'inputs' => ['no'],
            'extraFiles' => [],
            'options' => ['--check-guessed' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertSame([], $mappings);
            },
        ];

        yield 'guessed word orders are not asked without the option' => [
            'squadRows' => ['Мінус один,Айдер Усеінов'],
            'inputs' => [],
            'extraFiles' => [],
            'options' => [],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, array $mappings): void {
                self::assertStringNotContainsString('Перевірити ще', $display);
                self::assertSame([], $mappings);
            },
        ];
    }

    /**
     * @throws RandomException
     */
    public function testNeedsAnInteractiveTerminal(): void
    {
        self::bootKernel();
        $directory = $this->createTemporaryDirectory();

        $tester = new CommandTester(new Application(self::$kernel)->find('app:import:resolve-players'));
        $tester->execute(['directory' => $directory], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('needs an interactive terminal', $tester->getDisplay());
    }

    /**
     * @throws RandomException
     */
    public function testBrokenSourcesAreReported(): void
    {
        self::bootKernel();
        $directory = $this->createTemporaryDirectory();

        $tester = new CommandTester(new Application(self::$kernel)->find('app:import:resolve-players'));
        $tester->execute(['directory' => $directory], ['interactive' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('File not found', $tester->getDisplay());
    }

    private static function nameOf(PlayerMappingDTO $mapping): PersonNameDTO
    {
        self::assertNotNull($mapping->name, 'the decision for "' . $mapping->sourceName . '" has a name');

        return $mapping->name;
    }

    /**
     * @return list<PlayerMappingDTO>
     */
    private function readMappings(string $directory): array
    {
        return new PlayerMappingReader(new CsvFileReader(), new ImportTextNormalizer())
            ->read($directory . '/' . PlayerMappingReader::FILE_NAME);
    }
}
