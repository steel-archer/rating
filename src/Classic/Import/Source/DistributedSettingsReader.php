<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\DistributedSettingsDTO;
use App\Classic\Import\DTO\DistributedTournamentConfigDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use DateTimeImmutable;
use Exception;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/**
 * Reads the "distributed" section of tournaments.yaml: the synchronous tournaments taken from rating.chgk.info.
 */
final readonly class DistributedSettingsReader
{
    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    /**
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $directory): DistributedSettingsDTO
    {
        $path = $directory . '/' . TournamentFilesReader::FILE_NAME;
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }
        $data = Yaml::parseFile($path);
        $section = is_array($data) ? ($data['distributed'] ?? null) : null;
        if (!is_array($section) || !is_array($section['tournaments'] ?? null) || $section['tournaments'] === []) {
            throw new UnexpectedValueException($path . ': "distributed.tournaments" list is missing.');
        }

        $tournaments = [];
        foreach ($section['tournaments'] as $index => $node) {
            $context = 'distributed.tournaments[' . $index . ']';
            $ratingIds = is_array($node) ? ($node['rating_ids'] ?? null) : null;
            if (!is_array($ratingIds) || $ratingIds === [] || array_filter($ratingIds, static fn(mixed $id): bool => !is_int($id) || $id < 1) !== []) {
                throw new UnexpectedValueException($context . '.rating_ids must be a list of positive integers.');
            }
            $tournaments[] = new DistributedTournamentConfigDTO(
                $this->requireString($node, 'name', $context),
                array_values($ratingIds),
                $this->requireString($node, 'summary_title', $context),
                $this->readDate($node, 'started_at', $context),
                $this->readDate($node, 'ended_at', $context),
                array_values(array_map(
                    fn(mixed $name): string => $this->normalizer->collapseSpaces((string) $name),
                    [
                        ...(is_array($section['skip_teams'] ?? null) ? $section['skip_teams'] : []),
                        ...(is_array($node['skip_teams'] ?? null) ? $node['skip_teams'] : []),
                    ],
                )),
                $this->readAliases($node['team_aliases'] ?? []),
            );
        }

        return new DistributedSettingsDTO(
            $this->requireString($section, 'host', 'distributed'),
            $this->requireRelativePath($this->requireString($section, 'summary_file', 'distributed')),
            $tournaments,
        );
    }

    /**
     * @throws UnexpectedValueException
     */
    private function requireRelativePath(string $path): string
    {
        if (str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) {
            throw new UnexpectedValueException('File path must be relative and stay inside the import directory: ' . $path);
        }

        return $path;
    }

    /**
     * @return array<string, string>
     *
     * @throws UnexpectedValueException
     */
    private function readAliases(mixed $node): array
    {
        $aliases = [];
        foreach (is_array($node) ? $node : [] as $alias => $name) {
            if (!is_string($name)) {
                throw new UnexpectedValueException('team_aliases must map names to names.');
            }
            $aliases[$this->normalizer->collapseSpaces((string) $alias)] = $this->normalizer->collapseSpaces($name);
        }

        return $aliases;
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
