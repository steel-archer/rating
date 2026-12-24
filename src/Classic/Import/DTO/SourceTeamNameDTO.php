<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A team name as written in one of the source files.
 */
final readonly class SourceTeamNameDTO
{
    public function __construct(
        public string $name,
        public ?string $city,
        public string $source,
    ) {
    }
}
