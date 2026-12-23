<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class TeamResolutionDTO
{
    /**
     * @param list<ResolvedTeamDTO>   $teams
     * @param list<SimilarTeamPairDTO> $similarPairs
     */
    public function __construct(
        public array $teams,
        public array $similarPairs,
    ) {
    }
}
