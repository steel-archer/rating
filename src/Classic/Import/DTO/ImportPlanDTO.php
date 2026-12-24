<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Everything to write into the database, built from the files without touching the database.
 */
final readonly class ImportPlanDTO
{
    /**
     * @param array<int, PlannedPlayerDTO>  $players        by key, only the people that are used
     * @param list<PlannedTeamDTO>          $teams
     * @param list<PlannedTournamentDTO>    $tournaments    in chronological order
     * @param list<PlannedTeamPlayerDTO>    $teamPlayers
     * @param list<int>                     $venueRepresentativeKeys
     * @param list<string>                  $problems       make the import impossible
     */
    public function __construct(
        public ImportSettingsDTO $settings,
        public int $ownerKey,
        public array $venueRepresentativeKeys,
        public array $players,
        public array $teams,
        public array $tournaments,
        public array $teamPlayers,
        public array $problems,
    ) {
    }
}
