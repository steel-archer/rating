<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads team-ids.csv (team,id): teams that must get a given id when the import creates them. The file is optional.
 */
final readonly class TeamIdReader
{
    public const string FILE_NAME = 'team-ids.csv';

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return array<string, int> canonical team name => id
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
        $header = array_map(trim(...), array_shift($rows) ?? []);
        if (array_slice($header, 0, 2) !== ['team', 'id']) {
            throw new UnexpectedValueException($path . ': header must be "team,id".');
        }

        $ids = [];
        $used = [];
        foreach ($rows as $number => $row) {
            $where = $path . ' line ' . ($number + 2) . ': ';
            $name = $this->normalizer->collapseSpaces($row[0] ?? '');
            $id = trim($row[1] ?? '');
            if ($name === '' || !ctype_digit($id) || (int) $id < 1) {
                throw new UnexpectedValueException($where . 'a team name and a positive id are required.');
            }
            if (isset($ids[$name]) || isset($used[(int) $id])) {
                throw new UnexpectedValueException($where . 'the team or the id is given twice.');
            }
            $ids[$name] = (int) $id;
            $used[(int) $id] = true;
        }

        return $ids;
    }
}
