<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Structure of a tournament from tournaments.yaml: the results sheet, questions per tour
 * (numbering is continuous across the tours) and the questions removed after appeals.
 */
final readonly class TournamentStructureDTO
{
    /**
     * @param list<int> $questionsPerTour
     * @param list<int> $removedQuestions
     */
    public function __construct(
        public string $resultsPath,
        public array $questionsPerTour,
        public array $removedQuestions,
    ) {
    }

    public function toursCount(): int
    {
        return count($this->questionsPerTour);
    }

    public function questionsCount(): int
    {
        return array_sum($this->questionsPerTour);
    }

    /**
     * Number of the tour (starting from 1) a question belongs to, null when there is no such question.
     */
    public function tourOf(int $question): ?int
    {
        $last = 0;
        foreach ($this->questionsPerTour as $index => $count) {
            $last += $count;
            if ($question >= 1 && $question <= $last) {
                return $index + 1;
            }
        }

        return null;
    }
}
