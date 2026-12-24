<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\Person\PlayerMentionCollector;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Team\TeamNameResolver;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use UnexpectedValueException;

/**
 * Reads the import directory: tournaments, team names (merged into teams) and every
 * person mentioned in the squads and in tournaments.yaml.
 */
final readonly class ImportSourceLoader
{
    public const string TEAM_ALIASES_FILE = 'team-aliases.csv';

    public function __construct(
        private TournamentFilesReader $tournamentFilesReader,
        private TeamNameSourceReader $teamNameSourceReader,
        private TeamAliasReader $teamAliasReader,
        private TeamNameResolver $teamNameResolver,
        private PlayerMentionCollector $mentionCollector,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @throws ParseException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function load(string $directory): ImportSourcesDTO
    {
        $tournaments = $this->tournamentFilesReader->read($directory);
        $teamNames = $this->teamNameSourceReader->read(
            $tournaments,
            $directory . '/' . PlayerMentionCollector::BASE_SQUADS_FILE,
        );
        $aliases = $this->teamAliasReader->read($directory . '/' . self::TEAM_ALIASES_FILE);
        $teams = $this->teamNameResolver->resolve($teamNames, $aliases);

        return new ImportSourcesDTO(
            $tournaments,
            $teams,
            $this->mentionCollector->collect($directory, $tournaments, new TeamNameIndex($teams, $this->normalizer)),
        );
    }
}
