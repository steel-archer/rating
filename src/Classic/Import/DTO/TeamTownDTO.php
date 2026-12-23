<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use App\Classic\Import\Enum\TeamTownStatus;

/**
 * Result of choosing the town of a team.
 */
final readonly class TeamTownDTO
{
    /**
     * @param list<string> $cities cities met in the sources (informational)
     */
    public function __construct(
        public string $teamName,
        public TeamTownStatus $status,
        public ?string $townName,
        public array $cities,
    ) {
    }
}
