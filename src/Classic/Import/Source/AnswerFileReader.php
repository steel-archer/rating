<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\AnswerFileDTO;
use App\Classic\Import\DTO\TeamAnswersDTO;
use App\Classic\Import\DTO\TournamentStructureDTO;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads an answers file: team_no,team,city,tour,question,correct (one row per team and
 * question, "correct" is 1 or 0). Rows that cannot be used become problems, not exceptions.
 */
final readonly class AnswerFileReader
{
    private const array REQUIRED_COLUMNS = ['team', 'tour', 'question', 'correct'];

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $path, TournamentStructureDTO $structure, TeamNameIndex $teamIndex): AnswerFileDTO
    {
        $rows = $this->csvReader->read($path);
        $header = $rows === [] ? [] : array_shift($rows);
        $columns = [];
        foreach (self::REQUIRED_COLUMNS as $name) {
            $index = array_search($name, $header, true);
            if ($index === false) {
                throw new UnexpectedValueException($path . ': header must contain the "' . $name . '" column.');
            }
            $columns[$name] = $index;
        }

        /** @var array<string, array<int, bool>> $answers */
        $answers = [];
        $problems = [];
        foreach ($rows as $number => $row) {
            $where = basename($path) . ' line ' . ($number + 2) . ': ';
            $rawTeam = $this->normalizer->collapseSpaces($row[$columns['team']] ?? '');
            $tour = $this->toInt($row[$columns['tour']] ?? '');
            $question = $this->toInt($row[$columns['question']] ?? '');
            $correct = trim($row[$columns['correct']] ?? '');
            if ($rawTeam === '' || $tour === null || $question === null || !in_array($correct, ['0', '1'], true)) {
                $problems[] = $where . 'unreadable row (team, tour, question and 1/0 are required).';
                continue;
            }
            $team = $teamIndex->canonicalFor($rawTeam) ?? $rawTeam;
            $expectedTour = $structure->tourOf($question);
            if ($expectedTour === null) {
                $problems[] = $where . $team . ': question ' . $question . ' does not exist (1-' . $structure->questionsCount() . ').';
                continue;
            }
            if ($expectedTour !== $tour) {
                $problems[] = $where . $team . ': question ' . $question . ' is in tour ' . $expectedTour . ', not ' . $tour . '.';
                continue;
            }
            if (isset($answers[$team][$question])) {
                $problems[] = $where . $team . ': question ' . $question . ' is given twice.';
                continue;
            }
            $answers[$team][$question] = $correct === '1';
        }

        $teams = [];
        foreach ($answers as $team => $correctByQuestion) {
            ksort($correctByQuestion);
            $teams[] = new TeamAnswersDTO((string) $team, $correctByQuestion);
        }

        return new AnswerFileDTO($teams, $problems);
    }

    private function toInt(string $value): ?int
    {
        $value = trim($value);

        return ctype_digit($value) ? (int) $value : null;
    }
}
