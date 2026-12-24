<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\TeamAliasDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads team-aliases.csv (columns: alias, canonical, optional town).
 * A missing file means that no decisions have been made yet.
 */
final readonly class TeamAliasReader
{
    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return list<TeamAliasDTO>
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $rows = $this->csvReader->read($path);
        if ($rows === []) {
            return [];
        }

        $header = array_map(
            static fn(string $cell): string => mb_strtolower(trim($cell)),
            array_shift($rows),
        );
        $aliasIndex = array_search('alias', $header, true);
        $canonicalIndex = array_search('canonical', $header, true);
        $townIndex = array_search('town', $header, true);
        if ($aliasIndex === false || $canonicalIndex === false) {
            throw new UnexpectedValueException($path . ': header must contain "alias" and "canonical" columns.');
        }

        $aliases = [];
        foreach ($rows as $number => $row) {
            $alias = $this->normalizer->collapseSpaces($row[$aliasIndex] ?? '');
            $canonical = $this->normalizer->collapseSpaces($row[$canonicalIndex] ?? '');
            if ($alias === '' && $canonical === '') {
                continue;
            }

            if ($alias === '' || $canonical === '') {
                throw new UnexpectedValueException($path . ': row ' . ($number + 2) . ' needs both alias and canonical.');
            }

            $town = $townIndex === false ? '' : $this->normalizer->collapseSpaces($row[$townIndex] ?? '');
            $aliases[] = new TeamAliasDTO($alias, $canonical, $town === '' ? null : $town);
        }

        return $aliases;
    }
}
