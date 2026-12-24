<?php

declare(strict_types=1);

namespace App\Classic\Import\Check;

use App\Classic\Import\DTO\TeamAnswersDTO;
use App\Classic\Import\DTO\TeamResultDTO;
use App\Classic\Import\DTO\TeamScoreDTO;
use App\Classic\Import\DTO\TournamentCheckDTO;
use App\Classic\Import\DTO\TournamentFilesDTO;
use App\Classic\Import\DTO\TournamentStructureDTO;
use App\Classic\Import\Source\AnswerFileReader;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\ResultsFileReader;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Checks the answers of a tournament: the numbering of questions, the completeness of every
 * team, the scores against the results sheet (the removed questions do not count) and the
 * teams that have answers but no squad, or the other way round.
 */
final readonly class TournamentAnswerChecker
{
    private const int LISTED_QUESTIONS_LIMIT = 10;

    public function __construct(
        private AnswerFileReader $answerReader,
        private ResultsFileReader $resultsReader,
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function check(TournamentFilesDTO $tournament, TeamNameIndex $teamIndex): TournamentCheckDTO
    {
        $structure = $tournament->structure;
        if ($structure === null) {
            return new TournamentCheckDTO(
                $tournament->name,
                0,
                0,
                0,
                [],
                [],
                'no "questions_per_tour" in tournaments.yaml, the answers are not checked',
            );
        }

        $answerFile = $this->answerReader->read($tournament->answersPath, $structure, $teamIndex);
        $resultsFile = $this->resultsReader->read($structure->resultsPath, $teamIndex);
        $issues = [...$answerFile->problems, ...$resultsFile->problems];
        foreach ($structure->removedQuestions as $question) {
            if ($structure->tourOf($question) === null) {
                $issues[] = 'Removed question ' . $question . ' does not exist (1-' . $structure->questionsCount() . ').';
            }
        }

        $resultByTeam = [];
        foreach ($resultsFile->teams as $result) {
            if (count($result->tourScores) !== $structure->toursCount()) {
                $issues[] = $result->teamName . ': the results sheet has ' . count($result->tourScores)
                    . ' tour(s), tournaments.yaml has ' . $structure->toursCount() . '.';
            }
            if (array_sum($result->tourScores) !== $result->total) {
                $issues[] = $result->teamName . ': the total ' . $result->total
                    . ' in the results sheet differs from the sum of its tours ' . array_sum($result->tourScores) . '.';
            }
            $resultByTeam[$result->teamName] = $result;
        }

        $scores = [];
        $filledAnswers = [];
        $notes = [];
        $warnings = [];
        foreach ($answerFile->teams as $team) {
            $droppedFromTour = $this->droppedFromTour($team, $structure);
            if ($droppedFromTour !== null) {
                $notes[] = $team->teamName . ': no answers from tour ' . $droppedFromTour
                    . ', the team dropped out, its missing questions count as wrong.';
            }
            $tourScores = $this->tourScores($team, $structure, $droppedFromTour);
            if ($tourScores === null) {
                $issues[] = $this->missingQuestionsMessage($team, $structure);
                continue;
            }
            $scores[] = new TeamScoreDTO($team->teamName, array_sum($tourScores));
            $filledAnswers[] = $this->fillMissingAnswers($team, $structure);
            if (!isset($resultByTeam[$team->teamName])) {
                $issues[] = $team->teamName . ': has answers but is not in the results sheet.';
                continue;
            }
            $issues = [...$issues, ...$this->compareWithResult($tourScores, $resultByTeam[$team->teamName])];
        }

        $answerTeams = array_map(static fn(TeamAnswersDTO $team): string => $team->teamName, $answerFile->teams);
        foreach ($resultByTeam as $name => $unused) {
            if (!in_array($name, $answerTeams, true)) {
                $issues[] = $name . ': is in the results sheet but has no answers.';
            }
        }
        $squadTeams = $this->readSquadTeams($tournament->squadsPath, $teamIndex);
        foreach (array_diff($answerTeams, $squadTeams) as $name) {
            $warnings[] = $name . ': has answers but no squad, it is imported without players.';
        }
        foreach (array_unique(array_diff($squadTeams, $answerTeams)) as $name) {
            $issues[] = $name . ': has a squad but no answers.';
        }

        usort(
            $scores,
            static fn(TeamScoreDTO $first, TeamScoreDTO $second): int => [$second->score, $first->teamName] <=> [$first->score, $second->teamName],
        );

        return new TournamentCheckDTO(
            $tournament->name,
            $structure->toursCount(),
            $structure->questionsCount(),
            count($structure->removedQuestions),
            $scores,
            $issues,
            null,
            $notes,
            $warnings,
            $filledAnswers,
        );
    }

    /**
     * First tour of a team that dropped out: it has answers in the earlier tours and none in
     * this and every later one. Null when the team has answers (or gaps) otherwise.
     */
    private function droppedFromTour(TeamAnswersDTO $team, TournamentStructureDTO $structure): ?int
    {
        $answeredTours = [];
        foreach (array_keys($team->correctByQuestion) as $question) {
            $answeredTours[$structure->tourOf($question)] = true;
        }
        $lastAnswered = $answeredTours === [] ? 0 : max(array_keys($answeredTours));
        if ($lastAnswered === 0 || $lastAnswered === $structure->toursCount()) {
            return null;
        }

        return $lastAnswered + 1;
    }

    /**
     * Points of the team by tour (removed questions excluded), null when some question has no answer.
     * The questions of the tours a dropped team did not play count as wrong.
     *
     * @return list<int>|null
     */
    private function tourScores(TeamAnswersDTO $team, TournamentStructureDTO $structure, ?int $droppedFromTour): ?array
    {
        $removed = array_flip($structure->removedQuestions);
        $tourScores = array_fill(0, $structure->toursCount(), 0);
        for ($question = 1; $question <= $structure->questionsCount(); ++$question) {
            if (!isset($team->correctByQuestion[$question])) {
                if ($droppedFromTour !== null && $structure->tourOf($question) >= $droppedFromTour) {
                    continue;
                }

                return null;
            }
            if ($team->correctByQuestion[$question] && !isset($removed[$question])) {
                ++$tourScores[($structure->tourOf($question) ?? 1) - 1];
            }
        }

        return $tourScores;
    }

    /**
     * Every question of the tournament has an answer: the questions a dropped-out team did not play are wrong.
     */
    private function fillMissingAnswers(TeamAnswersDTO $team, TournamentStructureDTO $structure): TeamAnswersDTO
    {
        $answers = [];
        for ($question = 1; $question <= $structure->questionsCount(); ++$question) {
            $answers[$question] = $team->correctByQuestion[$question] ?? false;
        }

        return new TeamAnswersDTO($team->teamName, $answers);
    }

    private function missingQuestionsMessage(TeamAnswersDTO $team, TournamentStructureDTO $structure): string
    {
        $missing = [];
        for ($question = 1; $question <= $structure->questionsCount(); ++$question) {
            if (!isset($team->correctByQuestion[$question])) {
                $missing[] = $question;
            }
        }
        $listed = implode(', ', array_slice($missing, 0, self::LISTED_QUESTIONS_LIMIT));
        if (count($missing) > self::LISTED_QUESTIONS_LIMIT) {
            $listed .= ', ...';
        }

        return $team->teamName . ': ' . count($missing) . ' question(s) without an answer: ' . $listed . '.';
    }

    /**
     * @param list<int> $tourScores
     *
     * @return list<string>
     */
    private function compareWithResult(array $tourScores, TeamResultDTO $result): array
    {
        $issues = [];
        foreach ($tourScores as $index => $score) {
            $expected = $result->tourScores[$index] ?? null;
            if ($expected !== $score) {
                $issues[] = $result->teamName . ': tour ' . ($index + 1) . ' has ' . $score
                    . ' point(s) in the answers, ' . ($expected ?? 'nothing') . ' in the results sheet.';
            }
        }
        if (array_sum($tourScores) !== $result->total) {
            $issues[] = $result->teamName . ': ' . array_sum($tourScores) . ' point(s) in the answers, '
                . $result->total . ' in the results sheet.';
        }

        return $issues;
    }

    /**
     * Teams listed in the squads file (canonical names).
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    private function readSquadTeams(string $squadsPath, TeamNameIndex $teamIndex): array
    {
        $rows = $this->csvReader->read($squadsPath);
        array_shift($rows);
        $squadTeams = [];
        foreach ($rows as $row) {
            $name = $this->normalizer->collapseSpaces($row[0] ?? '');
            if ($name !== '' && !str_starts_with($name, '#')) {
                $squadTeams[] = $teamIndex->canonicalFor($name) ?? $name;
            }
        }

        return $squadTeams;
    }
}
