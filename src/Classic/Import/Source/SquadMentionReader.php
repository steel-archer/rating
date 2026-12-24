<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;

/**
 * Reads the people from squad files.
 *
 * A game squad file has the columns: team, captain, players 2-6, substitutes (one
 * cell, several people separated by commas). Base squads (base-squads.csv) have: team,
 * city, captain, players 2-9. The first row of both is a header.
 */
final readonly class SquadMentionReader
{
    private const int GAME_SQUAD_FIRST_PERSON_COLUMN = 1;

    private const int GAME_SQUAD_SUBSTITUTES_COLUMN = 7;

    private const int BASE_SQUAD_FIRST_PERSON_COLUMN = 2;

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return list<PersonMentionDTO>
     *
     * @throws RuntimeException
     */
    public function readGameSquads(string $path, string $source): array
    {
        $mentions = [];
        foreach ($this->dataRows($path) as $row) {
            $team = $this->normalizer->collapseSpaces($row[0]);
            $mentions = [
                ...$mentions,
                ...$this->readPeople($row, $team, $source, self::GAME_SQUAD_FIRST_PERSON_COLUMN, self::GAME_SQUAD_SUBSTITUTES_COLUMN - 1),
            ];

            foreach (preg_split('/[,;]/u', $row[self::GAME_SQUAD_SUBSTITUTES_COLUMN] ?? '') ?: [] as $substitute) {
                $name = $this->normalizer->collapseSpaces($substitute);
                if ($name !== '') {
                    $mentions[] = new PersonMentionDTO($name, $team, MentionRole::Substitute, $source);
                }
            }
        }

        return $mentions;
    }

    /**
     * @return list<PersonMentionDTO>
     *
     * @throws RuntimeException
     */
    public function readBaseSquads(string $path, string $source): array
    {
        $mentions = [];
        foreach ($this->dataRows($path) as $row) {
            $team = $this->normalizer->collapseSpaces($row[0]);
            $mentions = [
                ...$mentions,
                ...$this->readPeople($row, $team, $source, self::BASE_SQUAD_FIRST_PERSON_COLUMN, PHP_INT_MAX),
            ];
        }

        return $mentions;
    }

    /**
     * @param list<string> $row
     *
     * @return list<PersonMentionDTO>
     */
    private function readPeople(array $row, string $team, string $source, int $firstColumn, int $lastColumn): array
    {
        $mentions = [];
        for ($column = $firstColumn; $column <= min($lastColumn, count($row) - 1); $column++) {
            $name = $this->normalizer->collapseSpaces($row[$column]);
            if ($name === '') {
                continue;
            }

            $role = $column === $firstColumn ? MentionRole::Captain : MentionRole::Player;
            $mentions[] = new PersonMentionDTO($name, $team, $role, $source);
        }

        return $mentions;
    }

    /**
     * @return list<list<string>> rows with a team name, without the header
     *
     * @throws RuntimeException
     */
    private function dataRows(string $path): array
    {
        $rows = $this->csvReader->read($path);
        array_shift($rows);

        return array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->normalizer->collapseSpaces($row[0]) !== '',
        ));
    }
}
