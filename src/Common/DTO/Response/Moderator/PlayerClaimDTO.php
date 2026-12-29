<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Moderator;

use App\Common\DTO\Response\Player\SimilarPlayerDTO;

final readonly class PlayerClaimDTO
{
    public function __construct(
        public int $id,
        public string $userEmail,
        public bool $isNew,
        public ?int $playerId,
        public ?string $playerName,
        public bool $playerHasUser,
        public ?string $lastName,
        public ?string $firstName,
        public ?string $patronymic,
        public ?string $townName,
        public ?int $townId,
        public bool $townIsNew,
        public ?string $countryName,
        public ?int $countryId,
        /** @var list<SimilarPlayerDTO> */
        public array $similarPlayers = [],
        /** @var list<SimilarClaimDTO> */
        public array $similarClaims = [],
    ) {
    }
}
