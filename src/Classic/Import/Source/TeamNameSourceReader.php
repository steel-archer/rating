<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\SourceTeamNameDTO;
use App\Classic\Import\DTO\TournamentFilesDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Collects every team name (and city, where the source has one) from the
 * answers files, the game squad files and base-squads.csv.
 */
final readonly class TeamNameSourceReader
{
    private const string BASE_SQUADS_LABEL = 'базові склади';

    public function __construct(
        private CsvFileReader $csvReader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<TournamentFilesDTO> $tournaments
     *
     * @return list<SourceTeamNameDTO>
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(array $tournaments, string $baseSquadsPath): array
    {
        $names = [];
        foreach ($tournaments as $tournament) {
            array_push($names, ...$this->readAnswers($tournament->answersPath, $tournament->name . ' (результати)'));
            array_push($names, ...$this->readSquads($tournament->squadsPath, $tournament->name . ' (склади)', null));
        }

        if (is_file($baseSquadsPath)) {
            array_push($names, ...$this->readSquads($baseSquadsPath, self::BASE_SQUADS_LABEL, 1));
        }

        return $names;
    }

    /**
     * @return list<SourceTeamNameDTO>
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    private function readAnswers(string $path, string $source): array
    {
        $rows = $this->csvReader->read($path);
        $header = $rows === [] ? [] : array_shift($rows);
        $teamIndex = array_search('team', $header, true);
        $cityIndex = array_search('city', $header, true);
        if ($teamIndex === false || $cityIndex === false) {
            throw new UnexpectedValueException($path . ': header must contain "team" and "city" columns.');
        }

        $unique = [];
        foreach ($rows as $row) {
            $name = $this->normalizer->collapseSpaces($row[$teamIndex] ?? '');
            $city = $this->normalizer->collapseSpaces($row[$cityIndex] ?? '');
            if ($name === '') {
                continue;
            }

            $unique[$name . "\0" . $city] = new SourceTeamNameDTO($name, $city === '' ? null : $city, $source);
        }

        return array_values($unique);
    }

    /**
     * @return list<SourceTeamNameDTO>
     *
     * @throws RuntimeException
     */
    private function readSquads(string $path, string $source, ?int $cityIndex): array
    {
        $rows = $this->csvReader->read($path);
        array_shift($rows);

        $names = [];
        foreach ($rows as $row) {
            $name = $this->normalizer->collapseSpaces($row[0] ?? '');
            if ($name === '' || str_starts_with($name, '#')) {
                continue;
            }

            $city = $cityIndex === null ? '' : $this->normalizer->collapseSpaces($row[$cityIndex] ?? '');
            $names[] = new SourceTeamNameDTO($name, $city === '' ? null : $city, $source);
        }

        return $names;
    }
}
