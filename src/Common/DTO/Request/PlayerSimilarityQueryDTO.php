<?php

declare(strict_types=1);

namespace App\Common\DTO\Request;

/**
 * Person data to look for similar players by.
 */
final readonly class PlayerSimilarityQueryDTO
{
    public function __construct(
        public string $lastName,
        public string $firstName,
        public ?string $patronymic = null,
        public ?string $townName = null,
    ) {
    }
}
