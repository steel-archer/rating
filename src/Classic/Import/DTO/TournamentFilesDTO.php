<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Files of one tournament listed in tournaments.yaml (absolute paths).
 */
final readonly class TournamentFilesDTO
{
    public function __construct(
        public string $name,
        public string $answersPath,
        public string $squadsPath,
    ) {
    }
}
