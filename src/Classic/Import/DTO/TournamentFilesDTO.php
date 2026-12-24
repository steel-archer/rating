<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Files of one tournament listed in tournaments.yaml (absolute paths) and, when the
 * file describes it, the structure of the tournament.
 */
final readonly class TournamentFilesDTO
{
    public function __construct(
        public string $name,
        public string $answersPath,
        public string $squadsPath,
        public ?TournamentStructureDTO $structure = null,
    ) {
    }
}
