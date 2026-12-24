<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use App\Classic\Import\Enum\PlayerDecisionReason;

/**
 * Something about a person that the project owner has to decide.
 */
final readonly class PlayerDecisionDTO
{
    /**
     * @param string       $sourceName name shown in the report
     * @param list<string> $spellings  names as written in the sources that the owner has to decide
     *                                 in player-mapping.csv (annotations removed)
     * @param list<string> $teams      teams the name is mentioned with
     * @param list<string> $candidates players or names it can be confused with, for the report
     * @param list<PersonNameDTO>     $names           names of the people the question is about: one for most
     *                                                 reasons, two for names that look alike
     * @param list<ExistingPlayerDTO> $existingPlayers database players it can be confused with
     */
    public function __construct(
        public PlayerDecisionReason $reason,
        public string $sourceName,
        public array $spellings,
        public array $teams,
        public array $candidates,
        public array $names = [],
        public array $existingPlayers = [],
    ) {
    }
}
