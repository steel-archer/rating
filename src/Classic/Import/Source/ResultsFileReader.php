<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\ResultsFileDTO;
use App\Classic\Import\DTO\TeamResultDTO;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads the results sheet exported from Google Sheets. The header has "Команда", the
 * columns "N тур" and "Сума". Rows with #REF! (leftovers of the sheet) and empty rows are
 * ignored, the place and the shootout are not needed.
 */
final readonly class ResultsFileReader
{
    private const string TEAM_HEADER = 'Команда';
    private const string TOTAL_HEADER = 'Сума';

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $path, TeamNameIndex $teamIndex): ResultsFileDTO
    {
        $rows = $this->csvReader->read($path);
        $header = array_map($this->normalizer->collapseSpaces(...), array_shift($rows) ?? []);
        $teamColumn = array_search(self::TEAM_HEADER, $header, true);
        $totalColumn = array_search(self::TOTAL_HEADER, $header, true);
        $tourColumns = [];
        foreach ($header as $index => $title) {
            if (preg_match('/^(\d+) тур$/u', $title, $matches) === 1) {
                $tourColumns[(int) $matches[1]] = $index;
            }
        }
        if ($teamColumn === false || $totalColumn === false || $tourColumns === []) {
            throw new UnexpectedValueException(
                $path . ': header must contain "' . self::TEAM_HEADER . '", "N тур" and "' . self::TOTAL_HEADER . '" columns.',
            );
        }
        ksort($tourColumns);

        $teams = [];
        $problems = [];
        $seen = [];
        foreach ($rows as $number => $row) {
            $rawTeam = $this->normalizer->collapseSpaces($row[$teamColumn] ?? '');
            $cells = array_map(static fn(int $column): string => trim($row[$column] ?? ''), [...$tourColumns, $totalColumn]);
            if ($rawTeam === '' || in_array('#REF!', $cells, true)) {
                continue;
            }
            $where = basename($path) . ' line ' . ($number + 2) . ': ';
            $numbers = [];
            foreach ($cells as $cell) {
                if (!ctype_digit($cell)) {
                    $problems[] = $where . $rawTeam . ': "' . $cell . '" is not a number of points.';
                    continue 2;
                }
                $numbers[] = (int) $cell;
            }
            $team = $teamIndex->canonicalFor($rawTeam) ?? $rawTeam;
            if (isset($seen[$team])) {
                $problems[] = $where . $team . ' is listed twice.';
                continue;
            }
            $seen[$team] = true;
            $total = array_pop($numbers);
            $teams[] = new TeamResultDTO($team, $numbers, $total);
        }

        return new ResultsFileDTO($teams, $problems);
    }
}
