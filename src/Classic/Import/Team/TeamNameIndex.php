<?php

declare(strict_types=1);

namespace App\Classic\Import\Team;

use App\Classic\Import\DTO\TeamAliasDTO;
use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\Text\ImportTextNormalizer;

/**
 * Finds the canonical name of a team by any spelling met in the sources.
 */
final readonly class TeamNameIndex
{
    /**
     * @var array<string, string>
     */
    private array $canonicalByKey;


    /**
     * @param list<TeamAliasDTO> $aliases
     */
    public function __construct(
        TeamResolutionDTO $resolution,
        private ImportTextNormalizer $normalizer,
        array $aliases = [],
    ) {
        $canonicalByKey = [];
        foreach ($resolution->teams as $team) {
            foreach ($team->spellings as $spelling) {
                $canonicalByKey[$normalizer->teamKey($spelling)] = $team->canonicalName;
            }
            $canonicalByKey[$normalizer->teamKey($team->canonicalName)] = $team->canonicalName;
        }

        // Rows of team-aliases.csv for names that were met only in the other data (for example in the summary table).
        foreach ($aliases as $alias) {
            $canonicalByKey[$normalizer->teamKey($alias->alias)] ??= $alias->canonical;
        }
        $this->canonicalByKey = $canonicalByKey;
    }

    public function canonicalFor(string $spelling): ?string
    {
        return $this->canonicalByKey[$this->normalizer->teamKey($spelling)] ?? null;
    }
}
