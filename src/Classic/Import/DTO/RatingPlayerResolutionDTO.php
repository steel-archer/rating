<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class RatingPlayerResolutionDTO
{
    /**
     * @param array<int, ResolvedRatingPlayerDTO> $players  by rating id
     * @param list<string>                        $problems that need a decision in rating-player-mapping.csv
     * @param list<string>                        $warnings
     */
    public function __construct(
        public array $players,
        public array $problems,
        public array $warnings,
    ) {
    }
}
