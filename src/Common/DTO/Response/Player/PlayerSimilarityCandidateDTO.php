<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Player;

/**
 * A player picked from the database as a possible match before names are compared precisely.
 */
final readonly class PlayerSimilarityCandidateDTO
{
    public bool $hasUser;

    public function __construct(
        public int $id,
        public string $lastName,
        public string $firstName,
        public ?string $patronymic,
        public ?string $townName,
        ?int $userId,
    ) {
        $this->hasUser = $userId !== null;
    }
}
