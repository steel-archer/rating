<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use DateTimeImmutable;

/**
 * A synchronous tournament to import: where its results are and how it is named in our database.
 */
final readonly class DistributedTournamentConfigDTO
{
    /**
     * @param list<int>    $ratingIds records of rating.chgk.info that make the tournament (the first one gives the officials)
     * @param list<string>         $skipTeams    teams of the summary table that are not imported (the project owner decided so)
     * @param array<string,string> $teamAliases  name in the summary table => the name the team is known by in the other tournaments
     */
    public function __construct(
        public string $name,
        public array $ratingIds,
        public string $summaryTitle,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $endedAt,
        public array $skipTeams = [],
        public array $teamAliases = [],
    ) {
    }
}
