<?php

declare(strict_types=1);

namespace App\Classic\DTO\Response\Rollover;

/**
 * A player who is not carried over because they have already joined another team in the new season.
 */
final readonly class RolloverSkippedPlayerDTO
{
    public function __construct(
        public string $playerName,
        public string $teamName,
        public string $newTeamName,
    ) {
    }
}
