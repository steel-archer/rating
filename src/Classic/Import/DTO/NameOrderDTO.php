<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use App\Classic\Import\Enum\NameOrderConfidence;

/**
 * Result of splitting a written name into last name, first name and patronymic.
 */
final readonly class NameOrderDTO
{
    public function __construct(
        public ?PersonNameDTO $name,
        public NameOrderConfidence $confidence,
    ) {
    }
}
