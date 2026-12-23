<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\TournamentFilesDTO;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/**
 * Reads the list of tournaments and the paths of their data files from
 * tournaments.yaml. Paths are relative to the import directory and must stay inside it.
 */
final readonly class TournamentFilesReader
{
    public const string FILE_NAME = 'tournaments.yaml';

    /**
     * @return list<TournamentFilesDTO>
     *
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $directory): array
    {
        $path = $directory . '/' . self::FILE_NAME;
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }

        $data = Yaml::parseFile($path);
        if (!is_array($data) || !isset($data['tournaments']) || !is_array($data['tournaments'])) {
            throw new UnexpectedValueException($path . ': "tournaments" list is missing.');
        }

        $tournaments = [];
        foreach ($data['tournaments'] as $index => $tournament) {
            $context = 'tournaments[' . $index . ']';
            if (!is_array($tournament)) {
                throw new UnexpectedValueException($path . ': ' . $context . ' must be a map.');
            }

            $files = $tournament['files'] ?? null;
            $tournaments[] = new TournamentFilesDTO(
                $this->requireString($tournament, 'name', $context),
                $this->resolvePath($directory, $this->requireString($files, 'answers_file', $context . '.files')),
                $this->resolvePath($directory, $this->requireString($tournament, 'squads_file', $context)),
            );
        }

        return $tournaments;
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

        return trim($value);
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    private function resolvePath(string $directory, string $relative): string
    {
        if (str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true)) {
            throw new UnexpectedValueException('File path must be relative and stay inside the import directory: ' . $relative);
        }

        $path = $directory . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }

        return $path;
    }
}
