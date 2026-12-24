<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Command;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\RandomException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class ImportCentralizedCommandTest extends KernelTestCase
{
    use FixturesTrait;

    private const string TOURNAMENTS_YAML = <<<'YAML'
        tournaments:
            -   name: 'Тестовий турнір'
                files:
                    answers_file: answers.csv
                squads_file: squads.csv
        YAML;

    private const string STRUCTURED_YAML = <<<'YAML'
        tournaments:
            -   name: 'Тестовий турнір'
                files:
                    answers_file: answers.csv
                squads_file: squads.csv
                results_file: results.csv
                questions_per_tour: [1, 1]
                removed_questions: [2]
        YAML;

    private const string SQUADS_CSV = "Назва команди,ПІБ капітана\nМінус один,Іваненко Іван\n";

    private string $directory;

    /**
     * @throws RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/rating-import-test-' . bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param array<string, string> $files file name => content, written into the import directory
     * @param array<string, mixed>  $options
     */
    #[DataProvider('dataProvider')]
    public function testDryRun(
        array $files,
        array $options,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        foreach ($files as $name => $content) {
            file_put_contents($this->directory . '/' . $name, $content);
        }

        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:import:centralized'));
        $options = array_map(
            fn(mixed $value): mixed => $value === 'REPORT' ? $this->directory . '/report.md' : $value,
            $options,
        );
        $tester->execute(['directory' => $this->directory] + $options);

        self::assertSame($expectedStatus, $tester->getStatusCode(), $tester->getDisplay());
        // Long console messages are wrapped, compare the text with whitespace collapsed.
        $afterCallback((string) preg_replace('/\s+/', ' ', $tester->getDisplay()), $this->directory);
    }

    /**
     * @return iterable<string, array{
     *     files: array<string, string>,
     *     options: array<string, mixed>,
     *     expectedStatus: int,
     *     afterCallback: callable,
     * }>
     */
    public static function dataProvider(): iterable
    {
        yield 'everything resolved: variants are merged, nothing to decide' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ', 'Мінус Один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('[DRY RUN] Teams', $display);
                self::assertStringContainsString('Мінус один | Мінус Один', $display);
                self::assertMatchesRegularExpression('/Teams\s+1\s/', $display);
                self::assertStringContainsString('Nothing to decide', $display);
                self::assertStringNotContainsString('Similar names that need a decision', $display);
            },
        ];

        yield 'a city missing in the town directory needs a decision' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Нетутзнаходськ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('Teams whose town needs a decision', $display);
                self::assertStringContainsString('Нетутзнаходськ', $display);
                self::assertStringContainsString('missing', $display);
                self::assertStringContainsString('wait for a decision', $display);
            },
        ];

        yield 'different cities of one team are a conflict' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ', 'Мінус один,Одеса/Харків']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('conflict', $display);
                self::assertStringContainsString('Київ | Одеса/Харків', $display);
            },
        ];

        yield 'a team without any city is unknown' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('unknown', $display);
            },
        ];

        yield 'a town from team-aliases.csv settles the conflict' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ', 'Мінус один,Одеса/Харків']),
                'team-aliases.csv' => "alias,canonical,town\nМінус один,Мінус один,Київ\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('Nothing to decide', $display);
                self::assertStringNotContainsString('conflict', $display);
            },
        ];

        yield 'similar names without a decision are reported' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Команда номер 2,Київ', 'Команда №2,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('Similar names that need a decision', $display);
                self::assertStringContainsString('Команда номер 2', $display);
                self::assertStringContainsString('Команда №2', $display);
            },
        ];

        yield 'similar names merged by team-aliases.csv are no longer reported' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана\nКоманда номер 2,Іваненко Іван\n",
                'answers.csv' => self::answers(['Команда номер 2,Київ', 'Команда №2,Київ']),
                'team-aliases.csv' => "alias,canonical\nКоманда №2,Команда номер 2\nКоманда номер 2,Команда номер 2\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringNotContainsString('Similar names that need a decision', $display);
                self::assertMatchesRegularExpression('/Teams\s+1\s/', $display);
            },
        ];

        yield 'teams from squads and base squads are included' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV . "Західний Полюс,Рудик Юрій\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'base-squads.csv' => "Назва команди,Місто,ПІБ капітана\nЗахідний полюс,Київ,Рудик Юрій\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertMatchesRegularExpression('/Teams\s+2\s/', $display);
                self::assertStringContainsString('Західний Полюс', $display);
                self::assertStringContainsString('Західний полюс', $display);
            },
        ];

        yield 'people are counted and matched with the database' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана,p2,p3,p4,p5,p6,заміни\n"
                    . "Мінус один,Шевченко Тарас Григорович,Франко Іван,Іван Франко,Новак Петро Іванович,,,\"Леся Українка, Новак Петро\"\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('[DRY RUN] People', $display);
                self::assertMatchesRegularExpression('/Mentions in the sources\s+6\s/', $display);
                self::assertMatchesRegularExpression('/People\s+4\s/', $display);
                self::assertMatchesRegularExpression('/Matched with the database\s+3\s/', $display);
                self::assertMatchesRegularExpression('/To be created\s+1\s/', $display);
                self::assertStringContainsString('Nothing to decide', $display);
            },
        ];

        yield 'officials from tournaments.yaml are people too' => [
            'files' => [
                'tournaments.yaml' => "owner: 'Шевченко Тарас Григорович'\n" . self::TOURNAMENTS_YAML
                    . "\n        host: 'Новак Петро Іванович'\n",
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertMatchesRegularExpression('/Mentions in the sources\s+3\s/', $display);
                self::assertMatchesRegularExpression('/Matched with the database\s+1\s/', $display);
            },
        ];

        yield 'a name with an unclear word order needs a decision and the dialog is suggested' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана\nМінус один,Альбіна Кіт\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display, string $directory): void {
                self::assertStringContainsString('People that need a decision', $display);
                self::assertStringContainsString('order unclear', $display);
                self::assertStringContainsString('Альбіна Кіт', $display);
                self::assertStringContainsString('app:import:resolve-players', $display);
                self::assertFileDoesNotExist($directory . '/player-mapping.todo.csv');
            },
        ];

        yield 'a decision in player-mapping.csv settles the name' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана\nМінус один,Альбіна Кіт\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'player-mapping.csv' => "source_name,player_id,last_name,first_name\nАльбіна Кіт,new,Кіт,Альбіна\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertMatchesRegularExpression('/People\s+1\s/', $display);
                self::assertStringNotContainsString('People that need a decision', $display);
            },
        ];

        yield 'a guessed word order is listed but does not block' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана\nМінус один,Айдер Усеінов\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('Order of words guessed by endings', $display);
                self::assertStringContainsString('Усеінов', $display);
            },
        ];

        yield 'people can be listed by a part of the name, the kind of apostrophe does not matter' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана,p2,p3\nМінус один,Лукяненко Андрій Олексійович,Лук'яненко Андрій Олексійович,Шевченко Тарас Григорович\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'player-mapping.csv' => "source_name,player_id,last_name,first_name,patronymic\n"
                    . "Лукяненко Андрій Олексійович,new,Лукʼяненко,Андрій,Олексійович\n"
                    . "Лук'яненко Андрій Олексійович,new,Лукʼяненко,Андрій,Олексійович\n",
            ],
            'options' => ['--dry-run' => true, '--people' => 'Лукʼяненко'],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('People matching "Лукʼяненко"', $display);
                self::assertStringContainsString('Лукʼяненко Андрій Олексійович', $display);
                self::assertStringContainsString('Лукяненко Андрій Олексійович | Лук\'яненко Андрій Олексійович', $display);
                self::assertStringNotContainsString('Шевченко Тарас Григорович |', $display);
            },
        ];

        yield 'without a text all people are listed' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => "Назва команди,ПІБ капітана,p2\nМінус один,Шевченко Тарас Григорович,Іваненко Іван Петрович\n",
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true, '--people' => null],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertSame(2, substr_count($display, '[DRY RUN] People'));
                self::assertStringContainsString('Written as', $display);
                self::assertStringContainsString('Шевченко', $display);
                self::assertStringContainsString('Іваненко', $display);
            },
        ];

        yield 'the list of people is not printed without the option' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringNotContainsString('People matching', $display);
                self::assertStringNotContainsString('Written as', $display);
            },
        ];

        yield 'a mapping to a player that is not in the database is rejected' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'player-mapping.csv' => "source_name,player_id\nІваненко Іван,999999\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('player 999999', $display);
            },
        ];

        yield 'answers match the results sheet, removed questions do not count' => [
            'files' => [
                'tournaments.yaml' => self::STRUCTURED_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => "team_no,team,city,tour,question,correct\n1,Мінус один,Київ,1,1,1\n1,Мінус один,Київ,2,2,1\n",
                'results.csv' => "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,0,1\n",
            ],
            'options' => ['--dry-run' => true, '--report' => 'REPORT'],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display, string $directory): void {
                self::assertStringContainsString('[DRY RUN] Answers and results', $display);
                self::assertStringContainsString('Тестовий турнір', $display);
                self::assertStringNotContainsString('issues', $display);
                $report = (string) file_get_contents($directory . '/report.md');
                self::assertStringContainsString('## Тестовий турнір', $report);
                self::assertStringContainsString('2 tour(s), 2 question(s), 1 removed, 1 team(s) with full answers.', $report);
                self::assertStringContainsString('| 1 | Мінус один | 1 |', $report);
                self::assertStringContainsString('None.', $report);
            },
        ];
        yield 'a score that differs from the results sheet blocks and goes to the report' => [
            'files' => [
                'tournaments.yaml' => self::STRUCTURED_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => "team_no,team,city,tour,question,correct\n1,Мінус один,Київ,1,1,1\n1,Мінус один,Київ,2,2,1\n",
                'results.csv' => "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,1,2\n",
            ],
            'options' => ['--dry-run' => true, '--report' => 'REPORT'],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display, string $directory): void {
                self::assertStringContainsString('Тестовий турнір: issues', $display);
                self::assertStringContainsString('Мінус один: tour 2 has 0 point(s) in the answers, 1 in the results sheet.', $display);
                $report = (string) file_get_contents($directory . '/report.md');
                self::assertStringContainsString('### Issues (2)', $report);
                self::assertStringContainsString('- Мінус один: 1 point(s) in the answers, 2 in the results sheet.', $report);
            },
        ];
        yield 'a tournament without questions_per_tour is skipped with a note' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::SUCCESS,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('no "questions_per_tour" in tournaments.yaml', $display);
                self::assertStringContainsString('skipped', $display);
            },
        ];
        yield 'a missing results file is rejected' => [
            'files' => [
                'tournaments.yaml' => self::STRUCTURED_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('File not found', $display);
                self::assertStringContainsString('results.csv', $display);
            },
        ];
        yield 'questions_per_tour with a wrong value is rejected' => [
            'files' => [
                'tournaments.yaml' => str_replace('[1, 1]', '[1, 0]', self::STRUCTURED_YAML),
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'results.csv' => "№,Команда,Місто,1 тур,2 тур,Сума\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('questions_per_tour must be a list of positive integers', $display);
            },
        ];
        yield 'writing is refused without --dry-run' => [
            'files' => [],
            'options' => [],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('not implemented yet', $display);
            },
        ];

        yield 'missing tournaments.yaml' => [
            'files' => [],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('File not found', $display);
                self::assertStringContainsString('tournaments.yaml', $display);
            },
        ];

        yield 'a path leaving the import directory is rejected' => [
            'files' => [
                'tournaments.yaml' => str_replace('answers.csv', '../answers.csv', self::TOURNAMENTS_YAML),
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('must be relative and stay inside the import directory', $display);
            },
        ];

        yield 'an answers file without the team column is rejected' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => "name,city\nМінус один,Київ\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('header must contain "team" and "city" columns', $display);
            },
        ];

        yield 'team-aliases.csv with a wrong header is rejected' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'team-aliases.csv' => "from,to\nA,B\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('header must contain "alias" and "canonical" columns', $display);
            },
        ];

        yield 'one spelling mapped to two names is rejected' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
                'team-aliases.csv' => "alias,canonical\nМінус один,А\nмінус один,Б\n",
            ],
            'options' => ['--dry-run' => true],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('is mapped to different names', $display);
            },
        ];
    }

    /**
     * @param list<string> $teamsAndCities rows "team,city"
     */
    private static function answers(array $teamsAndCities): string
    {
        $csv = "team_no,team,city,tour,question,correct\n";
        foreach ($teamsAndCities as $number => $row) {
            $csv .= ($number + 1) . ',' . $row . ",1,1,1\n";
        }

        return $csv;
    }
}
