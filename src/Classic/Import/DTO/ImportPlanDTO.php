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
     * @param array<string, int>            $teamIds        team name => id the team must get when it is created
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
        public array $teamIds = [],
    ) {
    }

    /**
     * @param array<string, int> $teamIds
     */
    public function withTeamIds(array $teamIds): self
    {
        return new self(
            $this->settings,
            $this->ownerKey,
            $this->venueRepresentativeKeys,
            $this->players,
            $this->teams,
            $this->tournaments,
            $this->teamPlayers,
            $this->problems,
            $teamIds,
        );
    }
}
