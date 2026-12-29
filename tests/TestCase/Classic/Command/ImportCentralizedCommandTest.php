<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Command;

use App\Classic\Entity\SessionClaim;
use App\Classic\Entity\Team;
use App\Classic\Entity\TeamPlayer;
use App\Classic\Entity\TeamPlayerTransfer;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentOfficial;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Entity\TournamentSessionTeamPlayer;
use App\Classic\Enum\TournamentStatus;
use App\Common\Entity\Player;
use App\Common\Entity\Venue;
use App\Tests\FixturesTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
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
        season: '2025-2026'
        venue:
            name: 'Тестовий майданчик'
            town: 'Онлайн'
        owner: 'Шевченко Тарас Григорович'
        venue_representatives: ['Шевченко Тарас Григорович']
        tournaments:
            -   name: 'Тестовий турнір'
                files:
                    answers_file: answers.csv
                squads_file: squads.csv
                results_file: results.csv
                format: centralized
                online_mode: online
                tours_count: 2
                questions_per_tour: [1, 1]
                removed_questions: [2]
                started_at: '2026-02-21 14:00'
                ended_at: '2026-02-21'
                host: 'Шевченко Тарас Григорович'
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
                self::assertStringContainsString('[DRY RUN] Plan of the import', $display);
                self::assertMatchesRegularExpression('/Players to create\s+1\s/', $display);
                self::assertMatchesRegularExpression('/Players already in the database\s+1\s/', $display);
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
        yield 'writing is refused when a tournament has no questions_per_tour' => [
            'files' => [
                'tournaments.yaml' => self::TOURNAMENTS_YAML,
                'squads.csv' => self::SQUADS_CSV,
                'answers.csv' => self::answers(['Мінус один,Київ']),
            ],
            'options' => [],
            'expectedStatus' => Command::FAILURE,
            'afterCallback' => static function (string $display): void {
                self::assertStringContainsString('cannot be imported', $display);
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
     * @throws RandomException
     */
    public function testImportWritesEverythingAndRepeatsWithoutDuplicates(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeImportFiles();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $dryRun = $this->runImport(['--dry-run' => true]);
        self::assertSame(Command::SUCCESS, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertSame(0, $entityManager->getRepository(Tournament::class)->count([]));

        $first = $this->runImport([]);
        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString('The import is done', $first->getDisplay());
        $counts = $this->countRecords($entityManager);

        $entityManager->clear();
        $tournaments = $entityManager->getRepository(Tournament::class)->findBy([], ['startedAt' => 'ASC']);
        self::assertCount(2, $tournaments);
        self::assertSame('Тест 1', $tournaments[0]->getName());
        self::assertSame(TournamentStatus::Published, $tournaments[0]->getStatus());
        self::assertSame([2, 1], $tournaments[0]->getQuestionsPerTourMap());
        self::assertSame('Коцюбинський', $tournaments[0]->getCreatedBy()?->getLastName());
        self::assertSame('2025-2026', $tournaments[0]->getSeason()?->getName());

        // The imported tournament is archived: closed for editing, results and registration.
        self::assertTrue($tournaments[0]->isFrozen());
        self::assertFalse($tournaments[0]->isSubmissionOpen());
        self::assertFalse($tournaments[0]->isRegistrationOpen());
        self::assertFalse($tournaments[0]->isAppealOpen());

        $session = $entityManager->getRepository(TournamentSession::class)->findOneBy(['tournament' => $tournaments[0]]);
        self::assertNotNull($session);
        self::assertSame(2, $session->getEstimatedTeams());
        // The claims are dated by the tournament (the end is never before the start), not by the day of the import.
        $claim = $entityManager->getRepository(SessionClaim::class)->findOneBy(['session' => $session]);
        self::assertSame($tournaments[0]->getStartedAt()?->format('Y-m-d H:i'), $claim?->getCreatedAt()->format('Y-m-d H:i'));
        self::assertGreaterThanOrEqual($claim->getCreatedAt(), $claim->getResolvedAt());
        self::assertTrue($session->isOnline());
        self::assertSame('Франко', $session->getHost()->getLastName());
        self::assertSame('Коцюбинський', $session->getRepresentative()->getLastName());

        $officials = $entityManager->getRepository(TournamentOfficial::class)->findBy(['tournament' => $tournaments[0]]);
        $roles = array_map(
            static fn(TournamentOfficial $official): string => $official->getRole()->value . ':' . $official->getPlayer()->getLastName(),
            $officials,
        );
        sort($roles);
        self::assertSame(['editor:Новак', 'game_jury:Шевченко', 'organizer:Коцюбинський'], $roles);

        $team = $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Мінус один']);
        $sessionTeam = $entityManager->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $session, 'team' => $team]);
        self::assertNotNull($sessionTeam);
        self::assertSame(1, $sessionTeam->getScore());
        self::assertTrue($sessionTeam->isResultsSubmitted());
        $answers = $entityManager->getRepository(TournamentSessionTeamAnswer::class)->findBy(['tournamentSessionTeam' => $sessionTeam], ['questionNumber' => 'ASC']);
        self::assertSame(
            [[1, true, false], [2, false, false], [3, true, true]],
            array_map(
                static fn(TournamentSessionTeamAnswer $answer): array => [$answer->getQuestionNumber(), $answer->isCorrect(), $answer->isQuestionRemoved()],
                $answers,
            ),
        );

        // The squad of the first game: Шевченко is the captain, Гончаренко played only once and is a legionary.
        $members = $entityManager->getRepository(TournamentSessionTeamPlayer::class)->findBy(['tournamentSessionTeam' => $sessionTeam]);
        $byName = [];
        foreach ($members as $member) {
            $byName[$member->getPlayer()->getLastName()] = [$member->isCaptain(), $member->isLegionary()];
        }
        ksort($byName);
        self::assertSame(
            ['Гончаренко' => [false, true], 'Новак' => [false, false], 'Франко' => [false, false], 'Шевченко' => [true, false]],
            $byName,
        );

        // A team without a squad is imported without players.
        $teamWithoutSquad = $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Номер 6']);
        $emptySessionTeam = $entityManager->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $session, 'team' => $teamWithoutSquad]);
        self::assertNotNull($emptySessionTeam);
        self::assertSame(2, $emptySessionTeam->getScore());
        self::assertCount(0, $entityManager->getRepository(TournamentSessionTeamPlayer::class)->findBy(['tournamentSessionTeam' => $emptySessionTeam]));

        // The base squad: players of two tournaments, the captain of the newest game squad.
        $squad = $entityManager->getRepository(TeamPlayer::class)->findBy(['team' => $team]);
        $squadNames = array_map(static fn(TeamPlayer $teamPlayer): string => $teamPlayer->getPlayer()->getLastName(), $squad);
        sort($squadNames);
        self::assertSame(['Новак', 'Франко', 'Шевченко'], $squadNames);
        $captains = array_filter($squad, static fn(TeamPlayer $teamPlayer): bool => $teamPlayer->isCaptain());
        self::assertSame(['Шевченко'], array_values(array_map(static fn(TeamPlayer $teamPlayer): string => $teamPlayer->getPlayer()->getLastName(), $captains)));
        $transfers = $entityManager->getRepository(TeamPlayerTransfer::class)->findBy(['team' => $team]);
        self::assertCount(3, $transfers);
        self::assertSame(
            $tournaments[0]->getStartedAt()?->format('Y-m-d'),
            $transfers[0]->getDate()->format('Y-m-d'),
        );

        // A new player gets the town of the team.
        $newcomer = $entityManager->getRepository(Player::class)->findOneBy(['lastName' => 'Новак']);
        self::assertSame('Київ', $newcomer?->getTown()?->getName());

        // The import runs once: a second run is refused unless it is asked for on purpose.
        $entityManager->clear();
        $refused = $this->runImport([]);
        self::assertSame(Command::FAILURE, $refused->getStatusCode(), $refused->getDisplay());
        self::assertStringContainsString('is already in the database', (string) preg_replace('/\s+/', ' ', $refused->getDisplay()));
        self::assertSame($counts, $this->countRecords($entityManager));

        // The second run with --update changes nothing.
        $second = $this->runImport(['--update' => true]);
        self::assertSame(Command::SUCCESS, $second->getStatusCode(), $second->getDisplay());
        self::assertSame($counts, $this->countRecords($entityManager));
    }

    /**
     * @throws RandomException
     */
    public function testImportDoesNotDependOnTheKindOfApostrophe(): void
    {
        self::bootKernel();
        $objects = self::loadFixtures(['Entity/base.yaml', 'Entity/apostrophes.yaml']);
        $this->writeImportFiles();
        foreach ((array) glob($this->directory . '/*') as $path) {
            file_put_contents((string) $path, str_replace(
                ['Київ', 'Онлайн', 'Новак', 'Гончаренко Марія Іванівна'],
                [
                    "Кам\u{2019}янець-Подільський",
                    "Кам\u{02BC}янець-Подільський",
                    "Лук\u{02BC}янов",
                    "Солов'яненко Дем'ян В'ячеславович",
                ],
                (string) file_get_contents((string) $path),
            ));
        }
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $first = $this->runImport([]);
        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        $counts = $this->countRecords($entityManager);
        $entityManager->clear();

        // The name is stored with one kind of apostrophe, and the towns are the ones of the directory.
        $newcomer = $entityManager->getRepository(Player::class)->findOneBy(['firstName' => 'Петро']);
        self::assertSame("Лук'янов", $newcomer?->getLastName());
        self::assertSame($objects['town_ascii_apostrophe']->getId(), $newcomer->getTown()?->getId());
        $venue = $entityManager->getRepository(Venue::class)->findOneBy(['name' => 'Тестова ліга']);
        self::assertSame($objects['town_ascii_apostrophe']->getId(), $venue?->getTown()->getId());
        // Four players of base.yaml, two of apostrophes.yaml and the newcomer.
        self::assertSame(7, $counts[Player::class]);

        $second = $this->runImport(['--update' => true]);
        self::assertSame(Command::SUCCESS, $second->getStatusCode(), $second->getDisplay());
        self::assertSame($counts, $this->countRecords($entityManager));
    }

    /**
     * @throws RandomException
     */
    public function testImportIsRefusedWhenTheSameSquadPlayerIsInTwoTeamsOfOneTournament(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeImportFiles();
        file_put_contents(
            $this->directory . '/squads-1.csv',
            "Назва команди,ПІБ капітана,p2\nМінус один,Шевченко Тарас Григорович,Франко Іван Якович\nНомер 6,Франко Іван Якович,Новак Петро Іванович\n",
        );
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $result = $this->runImport([]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('is in the squads of two teams', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
        self::assertSame(0, $entityManager->getRepository(Tournament::class)->count([]));
        self::assertSame(4, $entityManager->getRepository(Player::class)->count([]));
    }

    /**
     * @throws RandomException
     */
    public function testTeamsGetTheIdsOfTeamIdsCsv(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeImportFiles();
        file_put_contents($this->directory . '/team-ids.csv', "team,id\nНомер 6,6\nМінус один,1\nНемає такої,50\n");
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $result = $this->runImport([]);

        self::assertSame(Command::SUCCESS, $result->getStatusCode(), $result->getDisplay());
        $entityManager->clear();
        self::assertSame(6, $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Номер 6'])?->getId());
        self::assertSame(1, $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Мінус один'])?->getId());
        self::assertStringContainsString('"Немає такої" (id 50) from team-ids.csv is not in this import', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));

        $repeat = $this->runImport(['--update' => true]);
        self::assertSame(Command::SUCCESS, $repeat->getStatusCode(), $repeat->getDisplay());
        self::assertSame(2, $entityManager->getRepository(Team::class)->count(['name' => ['Номер 6', 'Мінус один']]));
    }

    /**
     * @throws RandomException
     */
    public function testImportIsRolledBackWhenAnIdOfTeamIdsCsvIsTaken(): void
    {
        self::bootKernel();
        $objects = self::loadFixtures(['Entity/base.yaml']);
        $this->writeImportFiles();
        $takenId = $objects['team_alpha']->getId();
        file_put_contents($this->directory . '/team-ids.csv', "team,id\nМінус один," . $takenId . "\n");
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $result = $this->runImport([]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('is taken by the team "Альфа"', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
        self::assertSame(0, $entityManager->getRepository(Tournament::class)->count([]));
        self::assertNull($entityManager->getRepository(Team::class)->findOneBy(['name' => 'Мінус один']));
    }

    /**
     * @throws RandomException
     */
    public function testTeamIdsCsvWithADuplicateIsRejected(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeImportFiles();
        file_put_contents($this->directory . '/team-ids.csv', "team,id\nМінус один,5\nНомер 6,5\n");

        $result = $this->runImport(['--dry-run' => true]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('the team or the id is given twice', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runImport(array $options): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:import:centralized'));
        $tester->execute(['directory' => $this->directory] + $options);

        return $tester;
    }

    /**
     * @return array<string, int>
     */
    private function countRecords(EntityManagerInterface $entityManager): array
    {
        $counts = [];
        $classes = [
            Player::class,
            Team::class,
            Tournament::class,
            TournamentSession::class,
            TournamentSessionTeam::class,
            TournamentSessionTeamAnswer::class,
            TournamentSessionTeamPlayer::class,
            TournamentOfficial::class,
            TeamPlayer::class,
            TeamPlayerTransfer::class,
        ];
        foreach ($classes as $class) {
            $counts[$class] = $entityManager->getRepository($class)->count([]);
        }

        return $counts;
    }

    /**
     * Two tournaments of three questions in two tours (2 + 1, the last question of the first one
     * is removed), two teams. "Номер 6" has no squad.
     */
    private function writeImportFiles(): void
    {
        $first = new DateTimeImmutable('-2 months 14:00');
        $second = new DateTimeImmutable('-1 month 14:00');
        $tournament = static fn(string $suffix, string $name, DateTimeImmutable $start, string $removed, string $host): string => <<<YAML
                -   name: '{$name}'
                    files:
                        answers_file: answers-{$suffix}.csv
                    squads_file: squads-{$suffix}.csv
                    results_file: results-{$suffix}.csv
                    format: centralized
                    online_mode: online
                    tours_count: 2
                    questions_per_tour: [2, 1]
                    removed_questions: {$removed}
                    started_at: '{$start->format('Y-m-d H:i')}'
                    ended_at: '{$start->format('Y-m-d')}'
                    host: '{$host}'
                    editors:
                        1: ['Новак Петро Іванович']
                    game_jury: ['Шевченко Тарас Григорович']
            YAML;
        $yaml = <<<YAML
            season: '2025-2026'
            venue:
                name: 'Тестова ліга'
                town: 'Онлайн'
            owner: 'Коцюбинський Михайло Михайлович'
            venue_representatives: ['Коцюбинський Михайло Михайлович']
            tournaments:
            YAML . "\n" . $tournament('1', 'Тест 1', $first, '[3]', 'Франко Іван Якович')
            . "\n" . $tournament('2', 'Тест 2', $second, '[]', 'Франко Іван Якович') . "\n";
        file_put_contents($this->directory . '/tournaments.yaml', $yaml);

        $answers = "team_no,team,city,tour,question,correct\n"
            . "1,Мінус один,Київ,1,1,1\n1,Мінус один,Київ,1,2,0\n1,Мінус один,Київ,2,3,1\n"
            . "2,Номер 6,Київ,1,1,1\n2,Номер 6,Київ,1,2,1\n2,Номер 6,Київ,2,3,1\n";
        file_put_contents($this->directory . '/answers-1.csv', $answers);
        file_put_contents($this->directory . '/answers-2.csv', $answers);
        file_put_contents(
            $this->directory . '/results-1.csv',
            "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,0,1\n2,Номер 6,Київ,2,0,2\n",
        );
        file_put_contents(
            $this->directory . '/results-2.csv',
            "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,1,2\n2,Номер 6,Київ,2,1,3\n",
        );
        $header = "Назва команди,ПІБ капітана,p2,p3,p4,p5,p6,заміни\n";
        file_put_contents(
            $this->directory . '/squads-1.csv',
            $header . "Мінус один,Шевченко Тарас Григорович,Франко Іван Якович,Новак Петро Іванович,Гончаренко Марія Іванівна\n",
        );
        file_put_contents(
            $this->directory . '/squads-2.csv',
            $header . "Мінус один,Шевченко Тарас Григорович,Франко Іван Якович,Новак Петро Іванович\n",
        );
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
