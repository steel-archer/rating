<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use DateTimeImmutable;

/**
 * What the database already knows about teams and squads of the season.
 */
final readonly class ExistingSquadsDTO
{
    /**
     * @param array<int, string>                                          $squadTeamByPlayer  player id => team name of its squad
     * @param array<int, array<string, array<string, DateTimeImmutable>>>    $history            player id => team name => tournament name => start of the tournament
     * @param array<string, string>                                       $townByTeam         team name => town name
     * @param array<string, true>                                         $teamsWithCaptain   names of the teams whose squad has a captain
     */
    public function __construct(
        public array $squadTeamByPlayer,
        public array $history,
        public array $townByTeam,
        public array $teamsWithCaptain = [],
    ) {
    }
}
