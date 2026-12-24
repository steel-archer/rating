<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\SummaryTeamDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads the season summary table (sheet2.csv): team names in the first column, a block of columns
 * per tournament that starts under the tournament title in the first row. The block is
 * "Тур 1 ... Тур N, Сума, Місце, ТО".
 */
final readonly class SummaryTableReader
{
    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return list<SummaryTeamDTO> teams that have points in the tournament
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $path, string $title, int $toursCount): array
    {
        $rows = $this->csvReader->read($path);
        $titles = array_map($this->normalizer->collapseSpaces(...), array_shift($rows) ?? []);
        $start = array_search($this->normalizer->collapseSpaces($title), $titles, true);
        if ($start === false) {
            throw new UnexpectedValueException($path . ': title "' . $title . '" is not in the first row.');
        }
        array_shift($rows);

        $teams = [];
        foreach ($rows as $row) {
            $name = $this->normalizer->collapseSpaces($row[0] ?? '');
            if ($name === '') {
                continue;
            }
            $scores = [];
            for ($tour = 0; $tour < $toursCount; ++$tour) {
                $cell = trim($row[$start + $tour] ?? '');
                if (!is_numeric($cell)) {
                    continue 2;
                }
                $scores[] = (int) round((float) $cell);
            }
            $teams[] = new SummaryTeamDTO($name, $scores);
        }

        return $teams;
    }
}
