<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * The "distributed" part of tournaments.yaml.
 */
final readonly class DistributedSettingsDTO
{
    /**
     * @param list<DistributedTournamentConfigDTO> $tournaments
     */
    public function __construct(
        public string $hostName,
        public string $summaryFile,
        public array $tournaments,
    ) {
    }
}
