<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * What the import wrote: how many records of every kind were created and updated.
 */
final readonly class ImportResultDTO
{
    /**
     * @param array<string, int> $created kind of record => count
     * @param array<string, int> $updated kind of record => count
     * @param list<string>       $warnings
     */
    public function __construct(
        public array $created,
        public array $updated,
        public array $warnings,
    ) {
    }
}
