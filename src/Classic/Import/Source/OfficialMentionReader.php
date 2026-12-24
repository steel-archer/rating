<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/**
 * Reads the people written in tournaments.yaml: the owner, venue representatives and,
 * for every tournament, the host, co-organizers, editors and juries.
 */
final readonly class OfficialMentionReader
{
    private const array LIST_KEYS = [
        'co_organizers' => 'співорганізатор',
        'game_jury' => 'ігрове журі',
        'appeal_jury' => 'апеляційне журі',
    ];

    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    /**
     * @return list<PersonMentionDTO>
     *
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $directory): array
    {
        $path = $directory . '/' . TournamentFilesReader::FILE_NAME;
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }

        $data = Yaml::parseFile($path);
        if (!is_array($data)) {
            throw new UnexpectedValueException($path . ': a map was expected.');
        }

        $mentions = [];
        $this->addPeople($mentions, $data['owner'] ?? null, 'власник', $path);
        $this->addPeople($mentions, $data['venue_representatives'] ?? null, 'представник майданчика', $path);

        $tournaments = $data['tournaments'] ?? [];
        if (!is_array($tournaments)) {
            throw new UnexpectedValueException($path . ': "tournaments" must be a list.');
        }

        foreach ($tournaments as $tournament) {
            if (!is_array($tournament) || !is_string($tournament['name'] ?? null)) {
                throw new UnexpectedValueException($path . ': every tournament needs a name.');
            }

            $name = $tournament['name'];
            $this->addPeople($mentions, $tournament['host'] ?? null, $name . ': ведучий', $path);
            foreach (self::LIST_KEYS as $key => $label) {
                $this->addPeople($mentions, $tournament[$key] ?? null, $name . ': ' . $label, $path);
            }

            $editors = $tournament['editors'] ?? [];
            if (!is_array($editors)) {
                throw new UnexpectedValueException($path . ': "editors" of "' . $name . '" must be a map of tours.');
            }
            foreach ($editors as $tour => $people) {
                $this->addPeople($mentions, $people, $name . ': редактор, тур ' . $tour, $path);
            }
        }

        return $mentions;
    }

    /**
     * @param list<PersonMentionDTO> $mentions
     *
     * @throws UnexpectedValueException
     */
    private function addPeople(array &$mentions, mixed $people, string $source, string $path): void
    {
        if ($people === null) {
            return;
        }

        foreach (is_array($people) ? $people : [$people] as $person) {
            if (!is_string($person)) {
                throw new UnexpectedValueException($path . ': "' . $source . '" must contain names.');
            }

            $name = $this->normalizer->collapseSpaces($person);
            if ($name !== '') {
                $mentions[] = new PersonMentionDTO($name, null, MentionRole::Official, $source);
            }
        }
    }
}
