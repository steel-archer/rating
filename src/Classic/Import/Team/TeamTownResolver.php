<?php

declare(strict_types=1);

namespace App\Classic\Import\Team;

use App\Classic\Import\DTO\ResolvedTeamDTO;
use App\Classic\Import\DTO\TeamTownDTO;
use App\Classic\Import\Enum\TeamTownStatus;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Common\Repository\TownRepository;

/**
 * Chooses the town of a team. A town written in team-aliases.csv wins. Otherwise
 * the single city met in the sources is used. Several different cities, no city or
 * a city missing in the town directory need a decision of the project owner.
 */
final readonly class TeamTownResolver
{
    public function __construct(
        private TownRepository $townRepository,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<ResolvedTeamDTO> $teams
     *
     * @return list<TeamTownDTO>
     */
    public function resolveAll(array $teams): array
    {
        $townNames = [];
        foreach ($this->townRepository->findAll() as $town) {
            $name = $town->getName();
            $townNames[$this->normalizer->nameKey($name)][] = $name;
        }

        $result = [];
        foreach ($teams as $team) {
            $result[] = $this->resolve($team, $townNames);
        }

        return $result;
    }

    /**
     * @param array<string, list<string>> $townNames town names from the directory by their normalized name
     */
    private function resolve(ResolvedTeamDTO $team, array $townNames): TeamTownDTO
    {
        if ($team->townOverride !== null) {
            return $this->lookup($team, $team->townOverride, $townNames);
        }

        $distinctCities = [];
        foreach ($team->cities as $city) {
            $distinctCities[$this->normalizer->nameKey($city)] = $city;
        }

        return match (count($distinctCities)) {
            0 => new TeamTownDTO($team->canonicalName, TeamTownStatus::Unknown, null, $team->cities),
            1 => $this->lookup($team, (string) reset($distinctCities), $townNames),
            default => new TeamTownDTO($team->canonicalName, TeamTownStatus::Conflict, null, $team->cities),
        };
    }

    /**
     * @param array<string, list<string>> $townNames
     */
    private function lookup(ResolvedTeamDTO $team, string $townName, array $townNames): TeamTownDTO
    {
        $found = $townNames[$this->normalizer->nameKey($townName)] ?? [];

        return match (count($found)) {
            0 => new TeamTownDTO($team->canonicalName, TeamTownStatus::Missing, $townName, $team->cities),
            1 => new TeamTownDTO($team->canonicalName, TeamTownStatus::Resolved, $found[0], $team->cities),
            default => new TeamTownDTO($team->canonicalName, TeamTownStatus::Duplicate, $townName, $team->cities),
        };
    }
}
