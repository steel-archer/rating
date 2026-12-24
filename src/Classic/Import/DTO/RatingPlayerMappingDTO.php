<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A decision of the project owner from rating-player-mapping.csv about one person of rating.chgk.info.
 */
final readonly class RatingPlayerMappingDTO
{
    /**
     * @param int|null $playerId database player, null for a new player
     */
    public function __construct(
        public int $ratingId,
        public ?int $playerId,
        public ?PersonNameDTO $name,
    ) {
    }
}
