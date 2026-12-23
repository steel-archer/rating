<?php

declare(strict_types=1);

namespace App\Classic\Command;

use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\DTO\TeamTownDTO;
use App\Classic\Import\Source\TeamAliasReader;
use App\Classic\Import\Source\TeamNameSourceReader;
use App\Classic\Import\Source\TournamentFilesReader;
use App\Classic\Import\Team\TeamNameResolver;
use App\Classic\Import\Team\TeamTownResolver;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use UnexpectedValueException;

#[AsCommand(
    name: 'app:import:centralized',
    description: 'Import historical centralized tournaments (currently only the dry-run check of team names and towns)',
)]
final class ImportCentralizedCommand extends Command
{
    private const string DEFAULT_DIRECTORY = '/var/import';

    public function __construct(
        private readonly TournamentFilesReader $tournamentFilesReader,
        private readonly TeamNameSourceReader $teamNameSourceReader,
        private readonly TeamAliasReader $teamAliasReader,
        private readonly TeamNameResolver $teamNameResolver,
        private readonly TeamTownResolver $teamTownResolver,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'directory',
                InputArgument::OPTIONAL,
                'Directory with tournaments.yaml and the data files (defaults to var/import in the project)',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Check the sources and print a report without writing anything (the only mode for now)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->getOption('dry-run')) {
            $io->error('Writing to the database is not implemented yet. Run with --dry-run.');

            return Command::FAILURE;
        }

        $directoryArgument = $input->getArgument('directory');
        $directory = is_string($directoryArgument) && $directoryArgument !== ''
            ? rtrim($directoryArgument, '/')
            : $this->projectDir . self::DEFAULT_DIRECTORY;

        try {
            $tournaments = $this->tournamentFilesReader->read($directory);
            $names = $this->teamNameSourceReader->read($tournaments, $directory . '/base-squads.csv');
            $aliases = $this->teamAliasReader->read($directory . '/team-aliases.csv');
            $resolution = $this->teamNameResolver->resolve($names, $aliases);
        } catch (ParseException | RuntimeException | UnexpectedValueException $ex) {
            $io->error($ex->getMessage());

            return Command::FAILURE;
        }

        $towns = $this->teamTownResolver->resolveAll($resolution->teams);
        $unresolved = $this->report($io, $resolution, $towns, count($tournaments));

        if ($unresolved > 0) {
            $io->warning($unresolved . ' item(s) wait for a decision. Nothing was written (dry run).');

            return Command::FAILURE;
        }

        $io->success('Nothing to decide. Nothing was written (dry run).');

        return Command::SUCCESS;
    }

    /**
     * @param list<TeamTownDTO> $towns
     *
     * @return int number of items that need a decision
     */
    private function report(SymfonyStyle $io, TeamResolutionDTO $resolution, array $towns, int $tournamentCount): int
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
            ['Tournaments' => (string) $tournamentCount],
            ['Teams' => (string) count($resolution->teams)],
            ['Similar names to decide' => (string) count($resolution->similarPairs)],
            ['Towns to decide' => (string) count($townProblems)],
        );

        return count($resolution->similarPairs) + count($townProblems);
    }
}
