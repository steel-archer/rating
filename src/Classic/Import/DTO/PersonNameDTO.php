<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A person's name split into parts. The patronymic is optional.
 */
final readonly class PersonNameDTO
{
    public function __construct(
        public string $lastName,
        public string $firstName,
        public ?string $patronymic,
    ) {
    }

    public function fullName(): string
    {
        return trim($this->lastName . ' ' . $this->firstName . ' ' . ($this->patronymic ?? ''));
    }
}
