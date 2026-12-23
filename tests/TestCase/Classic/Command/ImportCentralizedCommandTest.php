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
        $tester->execute(['directory' => $this->directory] + $options);

        self::assertSame($expectedStatus, $tester->getStatusCode(), $tester->getDisplay());
        // Long console messages are wrapped, compare the text with whitespace collapsed.
        $afterCallback((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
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
