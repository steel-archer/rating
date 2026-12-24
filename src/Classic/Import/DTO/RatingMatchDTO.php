<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class RatingMatchDTO
{
    /**
     * @param list<MatchedRatingTeamDTO> $teams
     * @param list<string>               $problems
     * @param list<string>               $warnings teams of the summary table that are left out on purpose
     */
    public function __construct(
        public array $teams,
        public array $problems,
        public array $warnings = [],
    ) {
    }
}
