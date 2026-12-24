<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A row of the results sheet: points by tour and the total written in the sheet.
 */
final readonly class TeamResultDTO
{
    /**
     * @param list<int> $tourScores
     */
    public function __construct(
        public string $teamName,
        public array $tourScores,
        public int $total,
    ) {
    }
}
