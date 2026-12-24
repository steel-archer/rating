<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * One row of team-aliases.csv: a spelling of a team name found in the sources
 * and the canonical name it was agreed to be imported as.
 */
final readonly class TeamAliasDTO
{
    public function __construct(
        public string $alias,
        public string $canonical,
        public ?string $town,
    ) {
    }
}
