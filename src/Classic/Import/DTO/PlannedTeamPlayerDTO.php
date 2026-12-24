<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use DateTimeImmutable;

/**
 * A member of the base squad of a team for the season.
 */
final readonly class PlannedTeamPlayerDTO
{
    public function __construct(
        public string $teamName,
        public int $playerKey,
        public bool $isCaptain,
        public DateTimeImmutable $joinedAt,
    ) {
    }
}
