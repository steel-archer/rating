<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\RatingPlayerMappingDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads rating-player-mapping.csv: rating_id,player_id,last_name,first_name,patronymic. The file is
 * optional. "player_id" is a number of a database player or "new" (or empty) for a new player;
 * the name columns give the exact Ukrainian spelling of a new player.
 */
final readonly class RatingPlayerMappingReader
{
    public const string FILE_NAME = 'rating-player-mapping.csv';

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return array<int, RatingPlayerMappingDTO> by rating id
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
        $columns = array_flip($header);
        if (!isset($columns['rating_id'], $columns['player_id'])) {
            throw new UnexpectedValueException($path . ': header must contain "rating_id" and "player_id".');
        }

        $mappings = [];
        foreach ($rows as $number => $row) {
            $where = $path . ' line ' . ($number + 2) . ': ';
            $ratingId = trim($row[$columns['rating_id']] ?? '');
            if (!ctype_digit($ratingId) || (int) $ratingId < 1) {
                throw new UnexpectedValueException($where . 'rating_id must be a positive integer.');
            }
            $player = trim($row[$columns['player_id']] ?? '');
            if ($player !== '' && $player !== 'new' && (!ctype_digit($player) || (int) $player < 1)) {
                throw new UnexpectedValueException($where . 'player_id must be a number or "new".');
            }
            $last = $this->cell($row, $columns, 'last_name');
            $first = $this->cell($row, $columns, 'first_name');
            if (($last === '') !== ($first === '')) {
                throw new UnexpectedValueException($where . 'last_name and first_name go together.');
            }
            $patronymic = $this->cell($row, $columns, 'patronymic');
            $mappings[(int) $ratingId] = new RatingPlayerMappingDTO(
                (int) $ratingId,
                ctype_digit($player) ? (int) $player : null,
                $last === '' ? null : new PersonNameDTO($last, $first, $patronymic === '' ? null : $patronymic),
            );
        }

        return $mappings;
    }

    /**
     * @param list<string>       $row
     * @param array<string, int> $columns
     */
    private function cell(array $row, array $columns, string $name): string
    {
        return isset($columns[$name]) ? $this->normalizer->collapseSpaces($row[$columns[$name]] ?? '') : '';
    }
}
