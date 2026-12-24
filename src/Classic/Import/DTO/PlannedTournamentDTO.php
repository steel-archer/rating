<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A tournament with its single session and people, ready to be written.
 */
final readonly class PlannedTournamentDTO
{
    /**
     * @param list<int>                     $organizerKeys
     * @param list<int>                     $editorKeys
     * @param list<int>                     $gameJuryKeys
     * @param list<int>                     $appealJuryKeys
     * @param list<PlannedSessionTeamDTO>   $teams
     */
    public function __construct(
        public TournamentDetailsDTO $details,
        public int $hostKey,
        public array $organizerKeys,
        public array $editorKeys,
        public array $gameJuryKeys,
        public array $appealJuryKeys,
        public array $teams,
    ) {
    }
}
