<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class PlannedTeamDTO
{
    public function __construct(
        public string $name,
        public string $townName,
    ) {
    }
}
