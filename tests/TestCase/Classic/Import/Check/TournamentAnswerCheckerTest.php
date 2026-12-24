<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Check;

use App\Classic\Import\Check\TournamentAnswerChecker;
use App\Classic\Import\DTO\ResolvedTeamDTO;
use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\DTO\TeamScoreDTO;
use App\Classic\Import\DTO\TournamentFilesDTO;
use App\Classic\Import\DTO\TournamentStructureDTO;
use App\Classic\Import\Source\AnswerFileReader;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\ResultsFileReader;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use UnexpectedValueException;

class TournamentAnswerCheckerTest extends TestCase
{
    use TemporaryDirectoryTrait;

    private const string ANSWERS_HEADER = "team_no,team,city,tour,question,correct\n";
    private const string RESULTS_HEADER = "№,Команда ,Місто,1 тур,2 тур,Сума,Перестрілка\n";
    private const string SQUADS = "Назва команди,ПІБ капітана\nМінус один,Іваненко Іван\nНомер 6,Петренко Петро\n";

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectory();
        parent::tearDown();
    }

    /**
     * Two tours of two questions. "Мінус один" answers 1, 0 | 1, 1 (score 3, tour scores 1 and 2),
     * "Номер 6" answers 0, 0 | 1, 0 (score 1).
     *
     * @param list<string> $expectedIssues
     * @param list<string> $expectedWarnings
     * @param list<int>    $removedQuestions
     *
     * @throws RandomException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    #[DataProvider('dataProvider')]
    public function testCheck(
        string $answers,
        string $results,
        string $squads,
        array $removedQuestions,
        array $expectedIssues,
        ?string $expectedSkipNote = null,
        array $expectedWarnings = [],
    ): void {
        $directory = $this->createTemporaryDirectory();
        $this->writeFiles($directory, ['answers.csv' => $answers, 'results.csv' => $results, 'squads.csv' => $squads]);
        $tournament = new TournamentFilesDTO(
            'Тест',
            $directory . '/answers.csv',
            $directory . '/squads.csv',
            $expectedSkipNote === null
                ? new TournamentStructureDTO($directory . '/results.csv', [2, 2], $removedQuestions)
                : null,
        );

        $check = $this->createChecker()->check($tournament, $this->createTeamIndex());

        self::assertSame($expectedIssues, $check->issues);
        self::assertSame($expectedWarnings, $check->warnings);
        self::assertSame($expectedSkipNote, $check->skipNote);
    }

    /**
     * @return iterable<string, array{
     *     answers: string,
     *     results: string,
     *     squads: string,
     *     removedQuestions: list<int>,
     *     expectedIssues: list<string>,
     *     expectedSkipNote?: string|null,
     *     expectedWarnings?: list<string>,
     * }>
     */
    public static function dataProvider(): iterable
    {
        yield 'everything matches' => [
            'answers' => self::answers(),
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [],
        ];
        yield 'spellings of a team name are merged and the #REF! row is ignored' => [
            'answers' => str_replace('Мінус один', 'Мінус Один', self::answers()),
            'results' => self::results() . "10,Номер 6,Київ,0,#REF!,#REF!,0\n,,,,,,\n",
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [],
        ];
        yield 'a removed question does not count for any team' => [
            'answers' => self::answers(),
            'results' => "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,1,2\n2,Номер 6,Київ,0,1,1\n",
            'squads' => self::SQUADS,
            'removedQuestions' => [4],
            'expectedIssues' => [],
        ];
        yield 'a removed question that does not exist' => [
            'answers' => self::answers(),
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [5],
            'expectedIssues' => ['Removed question 5 does not exist (1-4).'],
        ];
        yield 'the score differs from the results sheet' => [
            'answers' => self::answers(),
            'results' => str_replace('1,Мінус один,Київ,1,2,3', '1,Мінус один,Київ,1,1,2', self::results()),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [
                'Мінус один: tour 2 has 2 point(s) in the answers, 1 in the results sheet.',
                'Мінус один: 3 point(s) in the answers, 2 in the results sheet.',
            ],
        ];
        yield 'the total of the results sheet differs from its tours' => [
            'answers' => self::answers(),
            'results' => str_replace('1,Мінус один,Київ,1,2,3', '1,Мінус один,Київ,1,2,4', self::results()),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [
                'Мінус один: the total 4 in the results sheet differs from the sum of its tours 3.',
                'Мінус один: 3 point(s) in the answers, 4 in the results sheet.',
            ],
        ];
        yield 'a team lacks some answers' => [
            'answers' => str_replace("2,Номер 6,Київ,2,4,0\n", '', self::answers()),
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => ['Номер 6: 1 question(s) without an answer: 4.'],
        ];
        yield 'a team that dropped out has the missing tours counted as wrong' => [
            'answers' => str_replace("2,Номер 6,Київ,2,3,1\n2,Номер 6,Київ,2,4,0\n", '', self::answers()),
            'results' => "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,2,3\n2,Номер 6,Київ,0,0,0\n",
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [],
        ];
        yield 'a gap inside a tour is not a dropout' => [
            'answers' => str_replace("2,Номер 6,Київ,1,2,0\n", '', self::answers()),
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => ['Номер 6: 1 question(s) without an answer: 2.'],
        ];
        yield 'a question given twice, one in the wrong tour and one that does not exist' => [
            'answers' => self::answers() . "1,Мінус один,Київ,1,1,0\n1,Мінус один,Київ,2,1,1\n1,Мінус один,Київ,3,5,1\n",
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [
                'answers.csv line 10: Мінус один: question 1 is given twice.',
                'answers.csv line 11: Мінус один: question 1 is in tour 1, not 2.',
                'answers.csv line 12: Мінус один: question 5 does not exist (1-4).',
            ],
        ];
        yield 'an unreadable answer row' => [
            'answers' => self::answers() . "1,Мінус один,Київ,1,1,yes\n",
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => ['answers.csv line 10: unreadable row (team, tour, question and 1/0 are required).'],
        ];
        yield 'teams missing in the results, in the answers and in the squads' => [
            'answers' => self::answers(),
            'results' => "№,Команда,Місто,1 тур,2 тур,Сума\n1,Мінус один,Київ,1,2,3\n3,Зненацька,Одеса,0,0,0\n",
            'squads' => "Назва команди,ПІБ капітана\nМінус один,Іваненко Іван\nЗненацька,Іваненко Іван\n",
            'removedQuestions' => [],
            'expectedIssues' => [
                'Номер 6: has answers but is not in the results sheet.',
                'Зненацька: is in the results sheet but has no answers.',
                'Зненацька: has a squad but no answers.',
            ],
            'expectedSkipNote' => null,
            'expectedWarnings' => ['Номер 6: has answers but no squad, it is imported without players.'],
        ];
        yield 'a results sheet with a wrong number of tours and a team listed twice' => [
            'answers' => self::answers(),
            'results' => "№,Команда,Місто,1 тур,Сума\n1,Мінус один,Київ,1,1\n2,Мінус один,Київ,1,1\n",
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [
                'results.csv line 3: Мінус один is listed twice.',
                'Мінус один: the results sheet has 1 tour(s), tournaments.yaml has 2.',
                'Мінус один: tour 2 has 2 point(s) in the answers, nothing in the results sheet.',
                'Мінус один: 3 point(s) in the answers, 1 in the results sheet.',
                'Номер 6: has answers but is not in the results sheet.',
            ],
        ];
        yield 'a tournament without the structure is skipped' => [
            'answers' => self::answers(),
            'results' => self::results(),
            'squads' => self::SQUADS,
            'removedQuestions' => [],
            'expectedIssues' => [],
            'expectedSkipNote' => 'no "questions_per_tour" in tournaments.yaml, the answers are not checked',
        ];
    }

    /**
     * @throws RandomException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function testScoresAreSortedAndDoNotCountRemovedQuestions(): void
    {
        $directory = $this->createTemporaryDirectory();
        $this->writeFiles($directory, [
            'answers.csv' => self::answers(),
            'results.csv' => self::results(),
            'squads.csv' => self::SQUADS,
        ]);
        $tournament = new TournamentFilesDTO(
            'Тест',
            $directory . '/answers.csv',
            $directory . '/squads.csv',
            new TournamentStructureDTO($directory . '/results.csv', [2, 2], [3]),
        );

        $check = $this->createChecker()->check($tournament, $this->createTeamIndex());

        self::assertEquals(
            [new TeamScoreDTO('Мінус один', 2), new TeamScoreDTO('Номер 6', 0)],
            $check->scores,
        );
        self::assertSame(2, $check->toursCount);
        self::assertSame(4, $check->questionsCount);
        self::assertSame(1, $check->removedQuestionsCount);
    }

    /**
     * @throws RandomException
     * @throws RuntimeException
     */
    public function testAnswersFileWithoutRequiredColumnIsRejected(): void
    {
        $directory = $this->createTemporaryDirectory();
        $this->writeFiles($directory, [
            'answers.csv' => "team,tour,question\nМінус один,1,1\n",
            'results.csv' => self::results(),
            'squads.csv' => self::SQUADS,
        ]);
        $tournament = new TournamentFilesDTO(
            'Тест',
            $directory . '/answers.csv',
            $directory . '/squads.csv',
            new TournamentStructureDTO($directory . '/results.csv', [2, 2], []),
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('header must contain the "correct" column');

        $this->createChecker()->check($tournament, $this->createTeamIndex());
    }

    /**
     * @throws RandomException
     * @throws RuntimeException
     */
    public function testResultsSheetWithoutTourColumnsIsRejected(): void
    {
        $directory = $this->createTemporaryDirectory();
        $this->writeFiles($directory, [
            'answers.csv' => self::answers(),
            'results.csv' => "№,Команда,Сума\n1,Мінус один,3\n",
            'squads.csv' => self::SQUADS,
        ]);
        $tournament = new TournamentFilesDTO(
            'Тест',
            $directory . '/answers.csv',
            $directory . '/squads.csv',
            new TournamentStructureDTO($directory . '/results.csv', [2, 2], []),
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('header must contain');

        $this->createChecker()->check($tournament, $this->createTeamIndex());
    }

    private static function answers(): string
    {
        return self::ANSWERS_HEADER
            . "1,Мінус один,Київ,1,1,1\n1,Мінус один,Київ,1,2,0\n1,Мінус один,Київ,2,3,1\n1,Мінус один,Київ,2,4,1\n"
            . "2,Номер 6,Київ,1,1,0\n2,Номер 6,Київ,1,2,0\n2,Номер 6,Київ,2,3,1\n2,Номер 6,Київ,2,4,0\n";
    }

    private static function results(): string
    {
        return self::RESULTS_HEADER . "1,Мінус один,Київ,1,2,3,0\n2,Номер 6,Київ,0,1,1,0\n";
    }

    private function createChecker(): TournamentAnswerChecker
    {
        $normalizer = new ImportTextNormalizer();
        $csvReader = new CsvFileReader();

        return new TournamentAnswerChecker(
            new AnswerFileReader($csvReader, $normalizer),
            new ResultsFileReader($csvReader, $normalizer),
            $csvReader,
            $normalizer,
        );
    }

    private function createTeamIndex(): TeamNameIndex
    {
        return new TeamNameIndex(
            new TeamResolutionDTO(
                [
                    new ResolvedTeamDTO('Мінус один', ['Мінус один', 'Мінус Один'], [], ['Київ'], null),
                    new ResolvedTeamDTO('Номер 6', ['Номер 6'], [], ['Київ'], null),
                ],
                [],
            ),
            new ImportTextNormalizer(),
        );
    }
}
