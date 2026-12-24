<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A player in the squad of a team in one tournament.
 */
final readonly class PlannedSquadMemberDTO
{
    public function __construct(
        public int $playerKey,
        public bool $isCaptain,
        public bool $isLegionary,
    ) {
    }
}
