<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use RuntimeException;

/**
 * Reads a CSV file into rows of strings. Blank lines are skipped, the UTF-8
 * BOM is removed, every cell is a string (never null).
 */
final readonly class CsvFileReader
{
    /**
     * @return list<list<string>>
     *
     * @throws RuntimeException
     */
    public function read(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open file: ' . $path);
        }

        $rows = [];
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                $rows[] = array_map(
                    static fn(?string $cell): string => $cell ?? '',
                    $row,
                );
            }
        } finally {
            fclose($handle);
        }

        if ($rows !== []) {
            $rows[0][0] = preg_replace('/^\x{FEFF}/u', '', $rows[0][0]) ?? $rows[0][0];
        }

        return $rows;
    }
}
