<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Import\DTO\ImportSettingsDTO;
use App\Classic\Import\DTO\TournamentDetailsDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use DateTimeImmutable;
use Exception;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/**
 * Reads everything the database import needs from tournaments.yaml: the venue, the owner,
 * the representatives and the description of every tournament.
 */
final readonly class ImportSettingsReader
{
    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    /**
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $directory): ImportSettingsDTO
    {
        $path = $directory . '/' . TournamentFilesReader::FILE_NAME;
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }
        $data = Yaml::parseFile($path);
        if (!is_array($data)) {
            throw new UnexpectedValueException($path . ': a map was expected.');
        }
        $venue = $data['venue'] ?? null;
        $tournaments = [];
        foreach ($data['tournaments'] ?? [] as $index => $tournament) {
            $tournaments[] = $this->readTournament($tournament, 'tournaments[' . $index . ']');
        }

        return new ImportSettingsDTO(
            $this->requireString($data, 'season', 'tournaments.yaml'),
            $this->requireString($venue, 'name', 'venue'),
            $this->requireString($venue, 'town', 'venue'),
            $this->requireString($data, 'owner', 'tournaments.yaml'),
            $this->readNames($data['venue_representatives'] ?? [], 'venue_representatives'),
            $tournaments,
        );
    }

    /**
     * @throws UnexpectedValueException
     */
    private function readTournament(mixed $node, string $context): TournamentDetailsDTO
    {
        if (!is_array($node)) {
            throw new UnexpectedValueException($context . ' must be a map.');
        }
        $format = TournamentFormat::tryFrom($this->requireString($node, 'format', $context));
        $onlineMode = TournamentOnlineMode::tryFrom($this->requireString($node, 'online_mode', $context));
        if ($format === null || $onlineMode === null) {
            throw new UnexpectedValueException($context . ': unknown format or online_mode.');
        }
        $questionsPerTour = $node['questions_per_tour'] ?? null;
        if (!is_array($questionsPerTour) || $questionsPerTour === [] || array_filter($questionsPerTour, static fn(mixed $count): bool => !is_int($count) || $count < 1) !== []) {
            throw new UnexpectedValueException($context . '.questions_per_tour must be a list of positive integers.');
        }
        if (($node['tours_count'] ?? null) !== count($questionsPerTour)) {
            throw new UnexpectedValueException($context . ': tours_count does not match questions_per_tour.');
        }

        $editors = [];
        foreach ($node['editors'] ?? [] as $names) {
            foreach ($this->readNames($names, $context . '.editors') as $name) {
                $editors[$this->normalizer->nameKey($name)] = $name;
            }
        }

        return new TournamentDetailsDTO(
            $this->requireString($node, 'name', $context),
            $format,
            $onlineMode,
            array_values($questionsPerTour),
            array_values(array_filter($node['removed_questions'] ?? [], is_int(...))),
            $this->readDate($node, 'started_at', $context),
            $this->readDate($node, 'ended_at', $context),
            $this->requireString($node, 'host', $context),
            $this->readNames($node['co_organizers'] ?? [], $context . '.co_organizers'),
            array_values($editors),
            $this->readNames($node['game_jury'] ?? [], $context . '.game_jury'),
            $this->readNames($node['appeal_jury'] ?? [], $context . '.appeal_jury'),
            is_string($node['discussion_link'] ?? null) ? trim($node['discussion_link']) : null,
            is_numeric($node['difficulty'] ?? null) ? (float) $node['difficulty'] : null,
            is_numeric($node['true_dl'] ?? null) ? (float) $node['true_dl'] : null,
        );
    }

    /**
     * @return list<string>
     *
     * @throws UnexpectedValueException
     */
    private function readNames(mixed $node, string $context): array
    {
        $names = [];
        foreach (is_array($node) ? $node : [$node] as $name) {
            if (!is_string($name)) {
                throw new UnexpectedValueException($context . ' must contain names.');
            }
            $name = $this->normalizer->collapseSpaces($name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function readDate(mixed $node, string $key, string $context): DateTimeImmutable
    {
        $value = $this->requireString($node, $key, $context);
        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            throw new UnexpectedValueException($context . '.' . $key . ' is not a date: ' . $value);
        }
    }

    /**
     * @throws UnexpectedValueException
     */
    private function requireString(mixed $node, string $key, string $context): string
    {
        $value = is_array($node) ? ($node[$key] ?? null) : null;
        if (!is_string($value) || trim($value) === '') {
            throw new UnexpectedValueException($context . '.' . $key . ' must be a non-empty string.');
        }

        return $this->normalizer->collapseSpaces($value);
    }
}
