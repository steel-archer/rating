<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class PlayerResolutionDTO
{
    /**
     * @param list<ResolvedPlayerDTO> $players
     * @param list<PlayerDecisionDTO> $decisions
     * @param list<GuessedOrderDTO>   $guessedOrders
     */
    public function __construct(
        public array $players,
        public array $decisions,
        public array $guessedOrders,
        public int $mentionCount,
    ) {
    }
}
