<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Player;

use DateTimeImmutable;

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
        public ?int $townId,
        public ?string $townName,
        public ?int $countryId,
        public ?string $countryName,
        ?int $userId,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->hasUser = $userId !== null;
    }
}
