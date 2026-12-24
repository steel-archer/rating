<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

final readonly class DialogResultDTO
{
    public function __construct(
        public int $answered,
        public int $skipped,
        public int $remaining,
        public bool $stoppedByUser,
    ) {
    }
}
