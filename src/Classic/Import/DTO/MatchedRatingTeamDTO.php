<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A team of the summary table found among the results of rating.chgk.info.
 */
final readonly class MatchedRatingTeamDTO
{
    public function __construct(
        public string $summaryName,
        public RatingTeamResultDTO $result,
        public ?string $oneTimeName = null,
    ) {
    }
}
