<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\ImportPlanDTO;
use App\Classic\Import\DTO\ImportResultDTO;
use App\Classic\Import\DTO\PlannedPlayerDTO;
use App\Classic\Import\DTO\PlannedSessionTeamDTO;
use App\Classic\Import\DTO\PlannedTournamentDTO;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console report about what the import is going to write (or has written).
 */
final readonly class PlanReportPrinter
{
    /**
     * @return int number of problems that make the import impossible
     */
    public function print(SymfonyStyle $io, ImportPlanDTO $plan, bool $dryRun): int
    {
        $io->title(($dryRun ? '[DRY RUN] ' : '') . 'Plan of the import');
        $rows = [];
        foreach ($plan->tournaments as $tournament) {
            $rows[] = [
                $tournament->details->name,
                $tournament->details->startedAt->format('Y-m-d H:i'),
                (string) count($tournament->teams),
                (string) count(array_filter(
                    $tournament->teams,
                    static fn(PlannedSessionTeamDTO $team): bool => $team->members === [],
                )),
            ];
        }
        $io->table(['Tournament', 'Starts', 'Teams', 'Teams without a squad'], $rows);

        $existing = count(array_filter(
            $plan->players,
            static fn(PlannedPlayerDTO $player): bool => $player->existingId !== null,
        ));
        $io->definitionList(
            ['Tournaments' => (string) count($plan->tournaments)],
            ['Teams' => (string) count($plan->teams)],
            ['Players in the plan' => (string) count($plan->players)],
            ['Players already in the database' => (string) $existing],
            ['Players to create' => (string) (count($plan->players) - $existing)],
            ['Base squad members (with a "joined" record each)' => (string) count($plan->teamPlayers)],
            ['Base squad captains' => (string) count(array_filter(
                $plan->teamPlayers,
                static fn($teamPlayer): bool => $teamPlayer->isCaptain,
            ))],
        );

        if ($plan->problems !== []) {
            $io->section('Problems that make the import impossible');
            $io->listing($plan->problems);
        }

        return count($plan->problems);
    }

    public function printResult(SymfonyStyle $io, ImportResultDTO $result): void
    {
        $io->title('Written to the database');
        $kinds = array_unique([...array_keys($result->created), ...array_keys($result->updated)]);
        $rows = [];
        foreach ($kinds as $kind) {
            $rows[] = [$kind, (string) ($result->created[$kind] ?? 0), (string) ($result->updated[$kind] ?? 0)];
        }
        $io->table(['Kind', 'Created', 'Updated'], $rows);
        foreach ($result->warnings as $warning) {
            $io->warning($warning);
        }
    }
}
