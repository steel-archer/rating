<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Score of a team calculated from its answers, without the removed questions.
 */
final readonly class TeamScoreDTO
{
    public function __construct(
        public string $teamName,
        public int $score,
    ) {
    }
}
