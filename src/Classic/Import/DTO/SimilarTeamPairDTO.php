<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Two different teams whose names look alike and still wait for a decision.
 */
final readonly class SimilarTeamPairDTO
{
    public function __construct(
        public string $first,
        public string $second,
        public float $ratio,
    ) {
    }
}
