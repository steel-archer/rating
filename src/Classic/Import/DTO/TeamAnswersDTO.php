<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Answers of one team in one tournament.
 */
final readonly class TeamAnswersDTO
{
    /**
     * @param array<int, bool> $correctByQuestion question number => answered correctly
     */
    public function __construct(
        public string $teamName,
        public array $correctByQuestion,
    ) {
    }
}
