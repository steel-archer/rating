<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * The common settings and the tournaments of tournaments.yaml.
 */
final readonly class ImportSettingsDTO
{
    /**
     * @param list<string>                $venueRepresentativeNames
     * @param list<TournamentDetailsDTO>  $tournaments              in the order of the file
     */
    public function __construct(
        public string $seasonName,
        public string $venueName,
        public string $venueTownName,
        public string $ownerName,
        public array $venueRepresentativeNames,
        public array $tournaments,
    ) {
    }
}
