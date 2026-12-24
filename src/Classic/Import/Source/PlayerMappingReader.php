<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads player-mapping.csv, the decisions of the project owner.
 *
 * Columns: source_name, team (optional), player_id (a number of a player from the
 * database or "new"), last_name, first_name, patronymic (the exact name to use, optional).
 * Other columns (the template player-mapping.todo.csv has "reason" and "candidates") are
 * ignored. A row with an empty player_id is not decided yet and is skipped.
 */
final readonly class PlayerMappingReader
{
    public const string FILE_NAME = 'player-mapping.csv';

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return list<PlayerMappingDTO>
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
        $columns = array_flip($header);
        if (!isset($columns['source_name'], $columns['player_id'])) {
            throw new UnexpectedValueException($path . ': header must contain "source_name" and "player_id" columns.');
        }

        $mappings = [];
        foreach ($rows as $number => $row) {
            $cell = fn(string $column): string => isset($columns[$column])
                ? $this->normalizer->collapseSpaces($row[$columns[$column]] ?? '')
                : '';
            $rowLabel = $path . ', row ' . ($number + 2);

            $sourceName = $cell('source_name');
            $playerId = $cell('player_id');
            if ($sourceName === '' || $playerId === '') {
                continue;
            }

            $team = $cell('team');
            $mappings[] = new PlayerMappingDTO(
                $sourceName,
                $team === '' ? null : $team,
                $this->parsePlayerId($playerId, $rowLabel),
                $this->parseName($cell('last_name'), $cell('first_name'), $cell('patronymic'), $rowLabel),
            );
        }

        return $mappings;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function parsePlayerId(string $value, string $rowLabel): ?int
    {
        if (mb_strtolower($value) === 'new') {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            throw new UnexpectedValueException($rowLabel . ': player_id must be a positive number or "new", got "' . $value . '".');
        }

        return $id;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function parseName(string $lastName, string $firstName, string $patronymic, string $rowLabel): ?PersonNameDTO
    {
        if ($lastName === '' && $firstName === '' && $patronymic === '') {
            return null;
        }

        if ($lastName === '' || $firstName === '') {
            throw new UnexpectedValueException($rowLabel . ': last_name and first_name must be given together.');
        }

        return new PersonNameDTO($lastName, $firstName, $patronymic === '' ? null : $patronymic);
    }
}
