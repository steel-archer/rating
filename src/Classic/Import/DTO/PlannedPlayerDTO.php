<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A person to put into the database. The key is the position of the person in the resolved people.
 */
final readonly class PlannedPlayerDTO
{
    /**
     * @param int|null $existingId        player id in the database, null for a new player
     * @param bool     $correctsExisting  rename the existing player to $name
     * @param string|null $townName       town of a new player (the town of the first team)
     */
    public function __construct(
        public int $key,
        public PersonNameDTO $name,
        public ?int $existingId,
        public bool $correctsExisting,
        public ?string $townName,
    ) {
    }
}
