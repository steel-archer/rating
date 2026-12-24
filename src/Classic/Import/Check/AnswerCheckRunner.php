<?php

declare(strict_types=1);

namespace App\Classic\Import\Check;

use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\DTO\TournamentCheckDTO;
use App\Classic\Import\DTO\TournamentFilesDTO;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Runs the answers check for every tournament of the import.
 */
final readonly class AnswerCheckRunner
{
    public function __construct(
        private TournamentAnswerChecker $checker,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @return list<TournamentCheckDTO>
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function run(ImportSourcesDTO $sources): array
    {
        $teamIndex = new TeamNameIndex($sources->teams, $this->normalizer);

        return array_map(
            fn(TournamentFilesDTO $tournament): TournamentCheckDTO => $this->checker->check($tournament, $teamIndex),
            $sources->tournaments,
        );
    }
}
