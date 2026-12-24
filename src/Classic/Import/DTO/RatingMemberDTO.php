<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class RatingMemberDTO
{
    public function __construct(
        public RatingPersonDTO $person,
        public bool $isCaptain,
    ) {
    }
}
