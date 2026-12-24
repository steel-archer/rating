<?php

declare(strict_types=1);

namespace App\Classic\Import\Rating;

use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Common\Repository\TownRepository;
use RuntimeException;
use UnexpectedValueException;

/**
 * Finds the town of our directory for a town name written on rating.chgk.info (Russian). The answers of the
 * project owner live in town-aliases.csv (alias,town); a name that is the same as a town of the directory
 * needs no row.
 */
final readonly class RatingTownResolver
{
    public const string FILE_NAME = 'town-aliases.csv';

    public function __construct(
        private TownRepository $townRepository,
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<string> $names towns written on rating.chgk.info
     *
     * @return array<string, string|null> written name => name of the town in the directory, null when unknown
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function resolveAll(array $names, string $aliasesPath): array
    {
        $townNames = [];
        foreach ($this->townRepository->findAll() as $town) {
            $townNames[$this->normalizer->nameKey($town->getName())][] = $town->getName();
        }

        $aliases = [];
        if (is_file($aliasesPath)) {
            $rows = $this->csvReader->read($aliasesPath);
            $header = array_map(trim(...), array_shift($rows) ?? []);
            if (array_slice($header, 0, 2) !== ['alias', 'town']) {
                throw new UnexpectedValueException($aliasesPath . ': header must be "alias,town".');
            }
            foreach ($rows as $row) {
                $aliases[$this->normalizer->nameKey($row[0] ?? '')] = $this->normalizer->collapseSpaces($row[1] ?? '');
            }
        }

        $resolved = [];
        foreach ($names as $name) {
            $key = $this->normalizer->nameKey($name);
            $target = $aliases[$key] ?? $name;
            $found = $townNames[$this->normalizer->nameKey($target)] ?? [];
            $resolved[$name] = count($found) === 1 ? $found[0] : null;
        }

        return $resolved;
    }
}
