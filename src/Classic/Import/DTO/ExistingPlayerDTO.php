<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A player that is already in the database.
 */
final readonly class ExistingPlayerDTO
{
    public function __construct(
        public int $id,
        public PersonNameDTO $name,
    ) {
    }
}
