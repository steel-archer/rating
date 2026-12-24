<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\DTO\TournamentFilesDTO;
use App\Classic\Import\Source\OfficialMentionReader;
use App\Classic\Import\Source\SquadMentionReader;
use App\Classic\Import\Team\TeamNameIndex;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use UnexpectedValueException;

/**
 * Gathers every person written in the import files: game squads, base squads, officials.
 * Team names are replaced with the canonical ones.
 */
final readonly class PlayerMentionCollector
{
    public const string BASE_SQUADS_FILE = 'base-squads.csv';
    public const string BASE_SQUADS_SOURCE = 'базові склади';
    public const string GAME_SQUAD_SOURCE_SUFFIX = ' (склад на гру)';

    public function __construct(
        private SquadMentionReader $squadReader,
        private OfficialMentionReader $officialReader,
    ) {
    }

    /**
     * @param list<TournamentFilesDTO> $tournaments
     *
     * @return list<PersonMentionDTO>
     *
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function collect(string $directory, array $tournaments, TeamNameIndex $teamIndex): array
    {
        $mentions = [];
        foreach ($tournaments as $tournament) {
            $mentions = [
                ...$mentions,
                ...$this->squadReader->readGameSquads($tournament->squadsPath, $tournament->name . self::GAME_SQUAD_SOURCE_SUFFIX),
            ];
        }

        $baseSquadsPath = $directory . '/' . self::BASE_SQUADS_FILE;
        if (is_file($baseSquadsPath)) {
            $mentions = [...$mentions, ...$this->squadReader->readBaseSquads($baseSquadsPath, self::BASE_SQUADS_SOURCE)];
        }

        $mentions = array_map(
            static fn(PersonMentionDTO $mention): PersonMentionDTO => $mention->teamName === null
                ? $mention
                : new PersonMentionDTO(
                    $mention->rawName,
                    $teamIndex->canonicalFor($mention->teamName) ?? $mention->teamName,
                    $mention->role,
                    $mention->source,
                ),
            $mentions,
        );

        return [...$mentions, ...$this->officialReader->read($directory)];
    }
}
