<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A team of a rating.chgk.info tournament: the answers mask (1 correct, 0 wrong, X removed) and the squad.
 */
final readonly class RatingTeamResultDTO
{
    /**
     * @param list<RatingMemberDTO> $members
     */
    public function __construct(
        public int $teamId,
        public string $teamName,
        public string $townName,
        public string $mask,
        public array $members,
    ) {
    }
}
