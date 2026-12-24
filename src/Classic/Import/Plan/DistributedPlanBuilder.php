<?php

declare(strict_types=1);

namespace App\Classic\Import\Plan;

use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Import\DTO\DistributedSettingsDTO;
use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\ExistingSquadsDTO;
use App\Classic\Import\DTO\ImportPlanDTO;
use App\Classic\Import\DTO\ImportSettingsDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlannedPlayerDTO;
use App\Classic\Import\DTO\PlannedSessionTeamDTO;
use App\Classic\Import\DTO\PlannedSquadMemberDTO;
use App\Classic\Import\DTO\PlannedTeamDTO;
use App\Classic\Import\DTO\PlannedTeamPlayerDTO;
use App\Classic\Import\DTO\PlannedTournamentDTO;
use App\Classic\Import\DTO\RatingMatchDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingPlayerResolutionDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use App\Classic\Import\DTO\ResolvedRatingPlayerDTO;
use App\Classic\Import\DTO\TournamentDetailsDTO;
use App\Classic\Import\Team\TeamNameIndex;
use DateTimeImmutable;

/**
 * Builds the plan of the synchronous tournaments taken from rating.chgk.info. The squads of the teams follow
 * the rule of the centralized import: a player who has no squad yet joins the team he played the most
 * tournaments for (the latest tournament decides a tie) when that is at least two tournaments of the season.
 */
final readonly class DistributedPlanBuilder
{
    private const int MIN_TOURNAMENTS_FOR_SQUAD = 2;
    private const int EXISTING_KEY_OFFSET = 10_000_000;
    private const int OWNER_KEY = -1;
    private const int HOST_KEY = -2;

    /**
     * @param list<RatingTournamentDTO>  $ratingTournaments same order as the configuration
     * @param list<RatingMatchDTO>       $matches           same order as the configuration
     * @param list<ExistingPlayerDTO>    $existingPlayers
     * @param array<string, string>      $knownTownByTeam   team name => town name from the centralized import and the database
     * @param array<string, string|null> $ratingTowns       town written on rating.chgk.info => town of the directory
     */
    public function build(
        ImportSettingsDTO $common,
        DistributedSettingsDTO $settings,
        array $ratingTournaments,
        array $matches,
        TeamNameIndex $teamIndex,
        array $knownTownByTeam,
        array $ratingTowns,
        array $existingPlayers,
        ExistingSquadsDTO $squads,
        RatingPlayerResolutionDTO $players,
    ): ImportPlanDTO {
        $problems = [...$players->problems];

        /** @var array<int, PlannedPlayerDTO> $usedPlayers */
        $usedPlayers = [];
        [$ownerKey, $ownerPlayer] = $this->namedPlayer($common->ownerName, self::OWNER_KEY, $existingPlayers);
        [$hostKey, $hostPlayer] = $this->namedPlayer($settings->hostName, self::HOST_KEY, $existingPlayers);
        $usedPlayers[$ownerKey] = $ownerPlayer;
        $usedPlayers[$hostKey] = $hostPlayer;

        // First pass: teams, towns, answers and who played for which team in which tournament.
        /** @var array<int, array<string, array<string, DateTimeImmutable>>> $played player key => team => tournament name => start */
        $played = [];
        $planned = [];
        $teamTowns = [];
        foreach ($settings->tournaments as $index => $config) {
            $rating = $ratingTournaments[$index];
            $problems = [...$problems, ...$matches[$index]->problems];
            $teams = [];
            $seenTeams = [];
            foreach ($matches[$index]->teams as $matched) {
                $teamName = $teamIndex->canonicalFor($matched->summaryName) ?? $matched->summaryName;
                if (isset($seenTeams[$teamName])) {
                    $problems[] = $config->name . ': two teams of the summary table are the same team "' . $teamName . '".';
                    continue;
                }
                $seenTeams[$teamName] = true;
                $town = $knownTownByTeam[$teamName] ?? $teamTowns[$teamName] ?? $ratingTowns[$matched->result->townName] ?? null;
                if ($town === null) {
                    $problems[] = $teamName . ': the town "' . $matched->result->townName . '" is not in the directory, add it to town-aliases.csv.';
                    continue;
                }
                $teamTowns[$teamName] = $town;

                $mask = $matched->result->mask;
                if (strlen($mask) !== $rating->questionsCount()) {
                    $problems[] = $config->name . ': ' . $teamName . ' has ' . strlen($mask) . ' answers, the tournament has '
                        . $rating->questionsCount() . ' questions.';
                    continue;
                }
                $answers = [];
                $removed = [];
                $score = 0;
                foreach (str_split($mask) as $position => $symbol) {
                    $answers[$position + 1] = $symbol === '1';
                    $score += $symbol === '1' ? 1 : 0;
                    if ($symbol === 'X') {
                        $removed[] = $position + 1;
                    }
                }

                $members = [];
                $captainKey = null;
                foreach ($matched->result->members as $member) {
                    $resolved = $players->players[$member->person->id] ?? null;
                    if ($resolved === null) {
                        continue;
                    }
                    $key = $this->keyOf($resolved);
                    $usedPlayers[$key] ??= $this->plannedPlayer($key, $resolved, $town);
                    $members[$key] = $key;
                    if ($member->isCaptain) {
                        $captainKey = $key;
                    }
                    $played[$key][$teamName][$config->name] = $config->startedAt;
                }
                $teams[] = [$teamName, $score, $answers, $removed, array_values($members), $captainKey, $matched->oneTimeName];
            }
            $planned[$index] = $teams;
        }

        // Players that were seen in other tournaments of the season keep that history.
        $playerKeysById = [];
        foreach ($usedPlayers as $key => $player) {
            if ($player->existingId === null) {
                continue;
            }
            $playerKeysById[$player->existingId] = $key;
            foreach ($squads->history[$player->existingId] ?? [] as $team => $tournaments) {
                foreach ($tournaments as $tournamentName => $start) {
                    $played[$key][$team][$tournamentName] ??= $start;
                }
            }
        }

        $squadTeamByKey = [];
        foreach ($squads->squadTeamByPlayer as $playerId => $team) {
            if (isset($playerKeysById[$playerId])) {
                $squadTeamByKey[$playerKeysById[$playerId]] = $team;
            }
        }
        $newTeamPlayers = [];
        foreach ($played as $key => $teams) {
            if (isset($squadTeamByKey[$key]) || $key === $ownerKey || $key === $hostKey) {
                continue;
            }
            $bestTeam = null;
            $bestScore = [0, 0];
            foreach ($teams as $team => $tournaments) {
                $latest = max(array_map(static fn(DateTimeImmutable $date): int => $date->getTimestamp(), $tournaments));
                $score = [count($tournaments), $latest];
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestTeam = $team;
                }
            }
            if ($bestTeam !== null && $bestScore[0] >= self::MIN_TOURNAMENTS_FOR_SQUAD) {
                $squadTeamByKey[$key] = $bestTeam;
                $newTeamPlayers[] = new PlannedTeamPlayerDTO(
                    $bestTeam,
                    $key,
                    false,
                    min(array_values($teams[$bestTeam])),
                );
            }
        }

        // A squad without a captain gets the captain of the latest tournament of the team (when he is in the squad).
        $captainByTeam = [];
        $captainStart = [];
        foreach ($planned as $index => $teams) {
            $start = $settings->tournaments[$index]->startedAt;
            foreach ($teams as [$teamName, , , , , $captainKey]) {
                if ($captainKey !== null && (!isset($captainStart[$teamName]) || $start > $captainStart[$teamName])) {
                    $captainByTeam[$teamName] = $captainKey;
                    $captainStart[$teamName] = $start;
                }
            }
        }
        foreach ($captainByTeam as $team => $key) {
            if (isset($squads->teamsWithCaptain[$team]) || ($squadTeamByKey[$key] ?? null) !== $team) {
                continue;
            }
            $replaced = false;
            foreach ($newTeamPlayers as $position => $teamPlayer) {
                if ($teamPlayer->teamName === $team && $teamPlayer->playerKey === $key) {
                    $newTeamPlayers[$position] = new PlannedTeamPlayerDTO($team, $key, true, $teamPlayer->joinedAt);
                    $replaced = true;
                }
            }
            if (!$replaced) {
                $newTeamPlayers[] = new PlannedTeamPlayerDTO($team, $key, true, min(array_values($played[$key][$team])));
            }
        }

        // Second pass: the tournaments with squads and legionaries.
        $plannedTournaments = [];
        $plannedTeams = [];
        foreach ($settings->tournaments as $index => $config) {
            $rating = $ratingTournaments[$index];
            $sessionTeams = [];
            $playerTeam = [];
            foreach ($planned[$index] as [$teamName, $score, $answers, $removed, $memberKeys, $captainKey, $oneTimeName]) {
                $plannedTeams[$teamName] = new PlannedTeamDTO($teamName, $teamTowns[$teamName]);
                $members = [];
                foreach ($memberKeys as $key) {
                    if (isset($playerTeam[$key]) && $playerTeam[$key] !== $teamName) {
                        $problems[] = $config->name . ': ' . $usedPlayers[$key]->name->fullName() . ' plays for two teams ('
                            . $playerTeam[$key] . ', ' . $teamName . ').';
                    }
                    $playerTeam[$key] = $teamName;
                    $members[] = new PlannedSquadMemberDTO($key, $key === $captainKey, ($squadTeamByKey[$key] ?? null) !== $teamName);
                }
                $sessionTeams[] = new PlannedSessionTeamDTO($teamName, $score, $answers, $members, $removed, $oneTimeName);
            }

            $details = new TournamentDetailsDTO(
                $config->name,
                TournamentFormat::Distributed,
                TournamentOnlineMode::Mixed,
                $rating->questionsPerTour,
                [],
                $config->startedAt,
                $config->endedAt,
                $settings->hostName,
                [],
                [],
                [],
                [],
                null,
                null,
                null,
            );
            $plannedTournaments[$index] = new PlannedTournamentDTO(
                $details,
                $hostKey,
                $this->officialKeys($rating->organizers, $players, $usedPlayers),
                $this->officialKeys($rating->editors, $players, $usedPlayers),
                $this->officialKeys($rating->gameJury, $players, $usedPlayers),
                $this->officialKeys($rating->appealJury, $players, $usedPlayers),
                $sessionTeams,
            );
        }
        usort(
            $plannedTournaments,
            static fn(PlannedTournamentDTO $first, PlannedTournamentDTO $second): int => $first->details->startedAt <=> $second->details->startedAt,
        );

        return new ImportPlanDTO(
            new ImportSettingsDTO($common->seasonName, $common->venueName, $common->venueTownName, $common->ownerName, [], []),
            $ownerKey,
            [],
            $usedPlayers,
            array_values($plannedTeams),
            $plannedTournaments,
            $newTeamPlayers,
            $problems,
        );
    }

    /**
     * @param list<RatingPersonDTO>        $people
     * @param array<int, PlannedPlayerDTO> $usedPlayers
     *
     * @return list<int>
     */
    private function officialKeys(array $people, RatingPlayerResolutionDTO $players, array &$usedPlayers): array
    {
        $keys = [];
        foreach ($people as $person) {
            $resolved = $players->players[$person->id] ?? null;
            if ($resolved === null) {
                continue;
            }
            $key = $this->keyOf($resolved);
            $usedPlayers[$key] ??= $this->plannedPlayer($key, $resolved, null);
            $keys[$key] = $key;
        }

        return array_values($keys);
    }

    private function keyOf(ResolvedRatingPlayerDTO $player): int
    {
        return $player->existingId !== null ? self::EXISTING_KEY_OFFSET + $player->existingId : ($player->sharedId ?? $player->person->id);
    }

    private function plannedPlayer(int $key, ResolvedRatingPlayerDTO $player, ?string $townName): PlannedPlayerDTO
    {
        return new PlannedPlayerDTO($key, $player->name, $player->existingId, false, $player->existingId === null ? $townName : null);
    }

    /**
     * A person written in Ukrainian ("Last First Patronymic"): a database player with the same name, otherwise a new one.
     *
     * @param list<ExistingPlayerDTO> $existingPlayers
     *
     * @return array{int, PlannedPlayerDTO}
     */
    private function namedPlayer(string $fullName, int $newKey, array $existingPlayers): array
    {
        $parts = explode(' ', $fullName);
        $name = new PersonNameDTO($parts[0], $parts[1] ?? '', $parts[2] ?? null);
        foreach ($existingPlayers as $existing) {
            if (
                mb_strtolower($existing->name->lastName) === mb_strtolower($name->lastName)
                && mb_strtolower($existing->name->firstName) === mb_strtolower($name->firstName)
                && ($name->patronymic === null || $existing->name->patronymic === null
                    || mb_strtolower($existing->name->patronymic) === mb_strtolower($name->patronymic))
            ) {
                $key = self::EXISTING_KEY_OFFSET + $existing->id;

                return [$key, new PlannedPlayerDTO($key, $existing->name, $existing->id, false, null)];
            }
        }

        return [$newKey, new PlannedPlayerDTO($newKey, $name, null, false, null)];
    }
}
