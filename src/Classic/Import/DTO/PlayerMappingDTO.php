<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A decision of the project owner from player-mapping.csv: a written name is
 * a player from the database ($playerId) or a new player ($playerId is null),
 * optionally with the exact name to use.
 */
final readonly class PlayerMappingDTO
{
    public function __construct(
        public string $sourceName,
        public ?string $teamName,
        public ?int $playerId,
        public ?PersonNameDTO $name,
    ) {
    }
}
