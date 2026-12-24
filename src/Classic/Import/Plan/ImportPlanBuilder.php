<?php

declare(strict_types=1);

namespace App\Classic\Import\Plan;

use App\Classic\Import\DTO\ImportPlanDTO;
use App\Classic\Import\DTO\ImportSettingsDTO;
use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\DTO\PlannedPlayerDTO;
use App\Classic\Import\DTO\PlannedSessionTeamDTO;
use App\Classic\Import\DTO\PlannedSquadMemberDTO;
use App\Classic\Import\DTO\PlannedTeamDTO;
use App\Classic\Import\DTO\PlannedTeamPlayerDTO;
use App\Classic\Import\DTO\PlannedTournamentDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\DTO\TeamTownDTO;
use App\Classic\Import\DTO\TournamentCheckDTO;
use App\Classic\Import\DTO\TournamentDetailsDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Person\PersonNameCleaner;
use App\Classic\Import\Person\PlayerLookup;
use App\Classic\Import\Person\PlayerMentionCollector;
use App\Classic\Import\Text\ImportTextNormalizer;
use DateTimeImmutable;
use UnexpectedValueException;

/**
 * Turns the checked sources into a plan of what to write into the database.
 *
 * Base squad rule: a player of a base squad list stays in that team. Any other player
 * belongs to the team he played the most tournaments for (the latest tournament decides
 * a tie) and joins its squad when that is at least two tournaments. Everyone outside the
 * squad of the team is a legionary there.
 */
final readonly class ImportPlanBuilder
{
    private const int MIN_TOURNAMENTS_FOR_SQUAD = 2;
    private const int MAX_BASE_SQUAD_SIZE = 9;

    public function __construct(
        private PersonNameCleaner $cleaner,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<TournamentCheckDTO> $checks
     * @param list<TeamTownDTO>        $towns
     */
    public function build(
        ImportSettingsDTO $settings,
        ImportSourcesDTO $sources,
        PlayerResolutionDTO $resolution,
        array $checks,
        array $towns,
    ): ImportPlanDTO {
        $lookup = new PlayerLookup($resolution, $this->cleaner, $this->normalizer);
        $problems = [];

        $tournaments = $settings->tournaments;
        usort(
            $tournaments,
            static fn(TournamentDetailsDTO $first, TournamentDetailsDTO $second): int => $first->startedAt <=> $second->startedAt,
        );
        $checkByName = [];
        foreach ($checks as $check) {
            $checkByName[$check->tournamentName] = $check;
        }

        // Squads of every tournament and the base squads: team => list of [player, role].
        /** @var array<int, array<string, list<array{int, MentionRole}>>> $gameSquads */
        $gameSquads = [];
        /** @var array<string, list<array{int, MentionRole}>> $baseSquads */
        $baseSquads = [];
        $mentionsBySource = [];
        foreach ($sources->mentions as $mention) {
            $mentionsBySource[$mention->source][] = $mention;
        }
        foreach ($tournaments as $number => $details) {
            $source = $details->name . PlayerMentionCollector::GAME_SQUAD_SOURCE_SUFFIX;
            $gameSquads[$number] = $this->groupByTeam($mentionsBySource[$source] ?? [], $lookup, $problems);
        }
        $baseSquads = $this->groupByTeam($mentionsBySource[PlayerMentionCollector::BASE_SQUADS_SOURCE] ?? [], $lookup, $problems);

        // Played tournaments: player => team => [tournament numbers].
        $played = [];
        foreach ($gameSquads as $number => $teams) {
            $seenInTournament = [];
            foreach ($teams as $team => $members) {
                foreach (array_unique(array_column($members, 0)) as $player) {
                    $played[$player][$team][] = $number;
                    if (isset($seenInTournament[$player]) && $seenInTournament[$player] !== $team) {
                        $problems[] = $tournaments[$number]->name . ': ' . $this->playerName($lookup, $player)
                            . ' is in the squads of two teams (' . $seenInTournament[$player] . ', ' . $team . ').';
                    }
                    $seenInTournament[$player] = $team;
                }
            }
        }

        $teamSquads = $this->buildTeamSquads($baseSquads, $played, $tournaments, $lookup, $problems);
        $teamPlayers = $this->buildTeamPlayers($teamSquads, $baseSquads, $gameSquads, $played, $tournaments);

        $plannedTournaments = [];
        $usedPlayers = [];
        $usedTeams = [];
        foreach ($tournaments as $number => $details) {
            $check = $checkByName[$details->name] ?? null;
            if ($check === null || $check->skipNote !== null) {
                $problems[] = $details->name . ': the answers were not checked, the tournament cannot be imported.';
                continue;
            }
            $scores = [];
            foreach ($check->scores as $score) {
                $scores[$score->teamName] = $score->score;
            }
            $sessionTeams = [];
            foreach ($check->teamAnswers as $answers) {
                $members = [];
                $squad = $gameSquads[$number][$answers->teamName] ?? [];
                $captain = null;
                foreach ($squad as [$player, $role]) {
                    if ($role === MentionRole::Captain) {
                        $captain = $player;
                    }
                }
                foreach (array_unique(array_column($squad, 0)) as $player) {
                    $members[] = new PlannedSquadMemberDTO(
                        $player,
                        $player === $captain,
                        !isset($teamSquads[$answers->teamName][$player]),
                    );
                    $usedPlayers[$player] = true;
                }
                $usedTeams[$answers->teamName] = true;
                $sessionTeams[] = new PlannedSessionTeamDTO(
                    $answers->teamName,
                    $scores[$answers->teamName] ?? 0,
                    $answers->correctByQuestion,
                    $members,
                );
            }
            $plannedTournaments[] = new PlannedTournamentDTO(
                $details,
                $this->officialKey($lookup, $details->hostName, $problems, $usedPlayers),
                $this->officialKeys($lookup, [$settings->ownerName, ...$details->organizerNames], $problems, $usedPlayers),
                $this->officialKeys($lookup, $details->editorNames, $problems, $usedPlayers),
                $this->officialKeys($lookup, $details->gameJuryNames, $problems, $usedPlayers),
                $this->officialKeys($lookup, $details->appealJuryNames, $problems, $usedPlayers),
                $sessionTeams,
            );
        }
        foreach ($teamPlayers as $teamPlayer) {
            $usedPlayers[$teamPlayer->playerKey] = true;
            $usedTeams[$teamPlayer->teamName] = true;
        }

        $ownerKey = $this->officialKey($lookup, $settings->ownerName, $problems, $usedPlayers);
        $representativeKeys = $this->officialKeys($lookup, $settings->venueRepresentativeNames, $problems, $usedPlayers);

        $townByTeam = [];
        foreach ($towns as $town) {
            $townByTeam[$town->teamName] = $town->townName;
        }
        $plannedTeams = [];
        foreach (array_keys($usedTeams) as $teamName) {
            $townName = $townByTeam[$teamName] ?? null;
            if ($townName === null) {
                $problems[] = $teamName . ': the town is not known.';
                continue;
            }
            $plannedTeams[] = new PlannedTeamDTO($teamName, $townName);
        }

        $plannedPlayers = [];
        foreach (array_keys($usedPlayers) as $key) {
            $player = $lookup->players()[$key];
            $firstTeam = $player->teams[0] ?? null;
            $plannedPlayers[$key] = new PlannedPlayerDTO(
                $key,
                $player->name,
                $player->existingId,
                $player->correctsExisting,
                $firstTeam === null ? null : ($townByTeam[$firstTeam] ?? null),
            );
        }

        return new ImportPlanDTO(
            $settings,
            $ownerKey,
            $representativeKeys,
            $plannedPlayers,
            $plannedTeams,
            $plannedTournaments,
            $teamPlayers,
            $problems,
        );
    }

    /**
     * @param list<PersonMentionDTO> $mentions
     * @param list<string>           $problems
     *
     * @return array<string, list<array{int, MentionRole}>>
     */
    private function groupByTeam(array $mentions, PlayerLookup $lookup, array &$problems): array
    {
        $teams = [];
        foreach ($mentions as $mention) {
            if ($mention->teamName === null) {
                continue;
            }
            try {
                $teams[$mention->teamName][] = [$lookup->indexOf($mention->rawName, $mention->teamName), $mention->role];
            } catch (UnexpectedValueException $ex) {
                $problems[] = $mention->source . ': ' . $ex->getMessage();
            }
        }

        return $teams;
    }

    /**
     * The squad of every team for the season: team => [player => true].
     *
     * @param array<string, list<array{int, MentionRole}>> $baseSquads
     * @param array<int, array<string, list<int>>>         $played
     * @param list<TournamentDetailsDTO>                   $tournaments
     * @param list<string>                                 $problems
     *
     * @return array<string, array<int, true>>
     */
    private function buildTeamSquads(array $baseSquads, array $played, array $tournaments, PlayerLookup $lookup, array &$problems): array
    {
        $squads = [];
        $inBaseSquad = [];
        foreach ($baseSquads as $team => $members) {
            foreach (array_unique(array_column($members, 0)) as $player) {
                if (isset($inBaseSquad[$player])) {
                    $problems[] = 'Base squads: ' . $this->playerName($lookup, $player) . ' is in two base squads ('
                        . $inBaseSquad[$player] . ', ' . $team . ').';
                    continue;
                }
                $inBaseSquad[$player] = $team;
                $squads[$team][$player] = true;
            }
            if (count($squads[$team] ?? []) > self::MAX_BASE_SQUAD_SIZE) {
                $problems[] = 'Base squads: ' . $team . ' has more than ' . self::MAX_BASE_SQUAD_SIZE . ' players.';
            }
        }

        foreach ($played as $player => $teams) {
            if (isset($inBaseSquad[$player])) {
                continue;
            }
            $bestTeam = null;
            $bestKey = [0, 0];
            foreach ($teams as $team => $numbers) {
                $key = [count($numbers), max($numbers)];
                if ($key > $bestKey) {
                    $bestKey = $key;
                    $bestTeam = $team;
                }
            }
            if ($bestTeam !== null && $bestKey[0] >= self::MIN_TOURNAMENTS_FOR_SQUAD) {
                $squads[$bestTeam][$player] = true;
            }
        }

        return $squads;
    }

    /**
     * @param array<string, array<int, true>>                  $teamSquads
     * @param array<string, list<array{int, MentionRole}>>     $baseSquads
     * @param array<int, array<string, list<array{int, MentionRole}>>> $gameSquads
     * @param array<int, array<string, list<int>>>             $played
     * @param list<TournamentDetailsDTO>                       $tournaments
     *
     * @return list<PlannedTeamPlayerDTO>
     */
    private function buildTeamPlayers(array $teamSquads, array $baseSquads, array $gameSquads, array $played, array $tournaments): array
    {
        $teamPlayers = [];
        $firstStart = $tournaments[0]->startedAt ?? new DateTimeImmutable();
        foreach ($teamSquads as $team => $players) {
            $captain = null;
            if (isset($baseSquads[$team])) {
                foreach ($baseSquads[$team] as [$player, $role]) {
                    if ($role === MentionRole::Captain && isset($players[$player])) {
                        $captain = $player;
                        break;
                    }
                }
            } else {
                // The newest game squad of the team with a captain that belongs to its squad.
                for ($number = count($tournaments) - 1; $number >= 0 && $captain === null; --$number) {
                    foreach ($gameSquads[$number][$team] ?? [] as [$player, $role]) {
                        if ($role === MentionRole::Captain && isset($players[$player])) {
                            $captain = $player;
                        }
                    }
                }
            }
            $teamFirstStart = $firstStart;
            foreach ($tournaments as $number => $details) {
                if (isset($gameSquads[$number][$team])) {
                    $teamFirstStart = $details->startedAt;
                    break;
                }
            }
            foreach (array_keys($players) as $player) {
                $numbers = $played[$player][$team] ?? [];
                $joinedAt = $numbers === [] ? $teamFirstStart : $tournaments[min($numbers)]->startedAt;
                $teamPlayers[] = new PlannedTeamPlayerDTO($team, $player, $player === $captain, $joinedAt);
            }
        }

        return $teamPlayers;
    }

    /**
     * @param list<string>   $problems
     * @param array<int,true> $usedPlayers
     */
    private function officialKey(PlayerLookup $lookup, string $name, array &$problems, array &$usedPlayers): int
    {
        try {
            $key = $lookup->indexOf($name, null);
        } catch (UnexpectedValueException $ex) {
            $problems[] = $ex->getMessage();

            return -1;
        }
        $usedPlayers[$key] = true;

        return $key;
    }

    /**
     * @param list<string>    $names
     * @param list<string>    $problems
     * @param array<int,true> $usedPlayers
     *
     * @return list<int>
     */
    private function officialKeys(PlayerLookup $lookup, array $names, array &$problems, array &$usedPlayers): array
    {
        $keys = [];
        foreach ($names as $name) {
            $key = $this->officialKey($lookup, $name, $problems, $usedPlayers);
            if ($key >= 0) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    private function playerName(PlayerLookup $lookup, int $key): string
    {
        return $lookup->players()[$key]->name->fullName();
    }
}
