<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\DTO\TeamTownDTO;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console report about team names and towns of the import dry run.
 */
final readonly class TeamReportPrinter
{
    /**
     * @param list<TeamTownDTO> $towns
     *
     * @return int number of items that need a decision
     */
    public function print(SymfonyStyle $io, TeamResolutionDTO $resolution, array $towns): int
    {
        $io->title('[DRY RUN] Teams');

        $townByTeam = [];
        foreach ($towns as $town) {
            $townByTeam[$town->teamName] = $town;
        }

        $rows = [];
        foreach ($resolution->teams as $team) {
            $town = $townByTeam[$team->canonicalName];
            $rows[] = [
                $team->canonicalName,
                count($team->spellings) > 1 ? implode(' | ', $team->spellings) : '-',
                (string) count($team->sources),
                $town->townName ?? implode(' | ', $team->cities),
                $town->status->value,
            ];
        }
        $io->table(['Team', 'Other spellings', 'Sources', 'Town', 'Town status'], $rows);

        $similarRows = array_map(
            static fn($pair): array => [$pair->first, $pair->second, (string) $pair->ratio],
            $resolution->similarPairs,
        );
        if ($similarRows !== []) {
            $io->section('Similar names that need a decision (add rows to team-aliases.csv)');
            $io->table(['Name', 'Looks like', 'Similarity'], $similarRows);
        }

        $townProblems = array_filter(
            $towns,
            static fn(TeamTownDTO $town): bool => $town->status->needsDecision(),
        );
        if ($townProblems !== []) {
            $io->section('Teams whose town needs a decision (set the town column in team-aliases.csv)');
            $townRows = $townProblems
                |> array_values(...)
                |> (static fn(array $problems): array => array_map(
                    static fn(TeamTownDTO $town): array => [
                        $town->teamName,
                        implode(' | ', $town->cities),
                        $town->status->value,
                    ],
                    $problems,
                ));
            $io->table(['Team', 'Cities in sources', 'Status'], $townRows);
        }

        $io->definitionList(
            ['Teams' => (string) count($resolution->teams)],
            ['Similar names to decide' => (string) count($resolution->similarPairs)],
            ['Towns to decide' => (string) count($townProblems)],
        );

        return count($resolution->similarPairs) + count($townProblems);
    }
}
