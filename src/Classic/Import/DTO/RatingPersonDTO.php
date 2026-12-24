<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A person as written on rating.chgk.info (Russian spelling).
 */
final readonly class RatingPersonDTO
{
    public function __construct(
        public int $id,
        public string $surname,
        public string $name,
        public ?string $patronymic,
    ) {
    }

    public function fullName(): string
    {
        return trim($this->surname . ' ' . $this->name . ' ' . ($this->patronymic ?? ''));
    }
}
