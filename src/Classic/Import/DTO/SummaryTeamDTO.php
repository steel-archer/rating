<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A team of the season summary table with its points by tour in one tournament.
 */
final readonly class SummaryTeamDTO
{
    /**
     * @param list<int>   $tourScores
     * @param string|null $originalName the name written in the summary table when it was replaced by the name of the team
     */
    public function __construct(
        public string $name,
        public array $tourScores,
        public ?string $originalName = null,
    ) {
    }
}
