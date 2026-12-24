<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A name whose last and first name were told apart only by the word endings.
 */
final readonly class GuessedOrderDTO
{
    public function __construct(
        public string $sourceName,
        public PersonNameDTO $name,
    ) {
    }
}
