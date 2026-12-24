<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Outcome of checking the answers of one tournament against its structure and results.
 */
final readonly class TournamentCheckDTO
{
    /**
     * @param list<TeamScoreDTO> $scores   by score, the best first; empty when the check was skipped
     * @param list<string>       $issues   everything that does not match
     * @param string|null        $skipNote why the check was skipped, null when it ran
     * @param list<string>       $notes    accepted deviations (for example a team that dropped out)
     * @param list<string>       $warnings do not block the import (for example a team without a squad)
     * @param list<TeamAnswersDTO> $teamAnswers answers of every team to every question (a dropped-out team has wrong answers where it did not play)
     */
    public function __construct(
        public string $tournamentName,
        public int $toursCount,
        public int $questionsCount,
        public int $removedQuestionsCount,
        public array $scores,
        public array $issues,
        public ?string $skipNote,
        public array $notes = [],
        public array $warnings = [],
        public array $teamAnswers = [],
    ) {
    }
}
