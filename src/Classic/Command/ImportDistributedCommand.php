<?php

declare(strict_types=1);

namespace App\Classic\Command;

use App\Classic\Import\DTO\DistributedSettingsDTO;
use App\Classic\Import\DTO\RatingMatchDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use App\Classic\Import\DTO\SummaryTeamDTO;
use App\Classic\Import\Person\ExistingPlayerProvider;
use App\Classic\Import\Person\ExistingSquadsProvider;
use App\Classic\Import\Plan\DistributedPlanBuilder;
use App\Classic\Import\Rating\RatingPlayerResolver;
use App\Classic\Import\Rating\RatingTeamMatcher;
use App\Classic\Import\Rating\RatingTownResolver;
use App\Classic\Import\Report\DistributedReportPrinter;
use App\Classic\Import\Report\PlanReportPrinter;
use App\Classic\Import\Source\DistributedSettingsReader;
use App\Classic\Import\Source\ImportSettingsReader;
use App\Classic\Import\Source\ImportSourceLoader;
use App\Classic\Import\Source\RatingFilesReader;
use App\Classic\Import\Source\RatingPlayerMappingReader;
use App\Classic\Import\Source\SummaryTableReader;
use App\Classic\Import\Source\TeamAliasReader;
use App\Classic\Import\Source\TeamIdReader;
use App\Classic\Import\Team\TeamNameIndex;
use App\Classic\Import\Team\TeamTownResolver;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Write\ImportWriter;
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
use Throwable;
use UnexpectedValueException;

#[AsCommand(
    name: 'app:import:distributed',
    description: 'Import historical synchronous tournaments from the files of rating.chgk.info (--dry-run only checks and prints the plan)',
)]
final class ImportDistributedCommand extends Command
{
    private const string DEFAULT_DIRECTORY = '/var/import';
    private const string RATING_DIRECTORY = '/rating';

    public function __construct(
        private readonly ImportSourceLoader $sourceLoader,
        private readonly ImportSettingsReader $commonSettingsReader,
        private readonly DistributedSettingsReader $distributedSettingsReader,
        private readonly RatingFilesReader $ratingFilesReader,
        private readonly SummaryTableReader $summaryReader,
        private readonly RatingTeamMatcher $teamMatcher,
        private readonly RatingPlayerMappingReader $mappingReader,
        private readonly RatingPlayerResolver $playerResolver,
        private readonly RatingTownResolver $townResolver,
        private readonly TeamTownResolver $teamTownResolver,
        private readonly ExistingPlayerProvider $existingPlayerProvider,
        private readonly ExistingSquadsProvider $existingSquadsProvider,
        private readonly DistributedPlanBuilder $planBuilder,
        private readonly DistributedReportPrinter $reportPrinter,
        private readonly PlanReportPrinter $planReportPrinter,
        private readonly ImportWriter $importWriter,
        private readonly ImportTextNormalizer $normalizer,
        private readonly TeamAliasReader $teamAliasReader,
        private readonly TeamIdReader $teamIdReader,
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
                'players-report',
                null,
                InputOption::VALUE_REQUIRED,
                'Write the list of people with their Ukrainian names into this CSV file',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Check the sources and print the plan without writing anything',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $directoryArgument = $input->getArgument('directory');
        $directory = is_string($directoryArgument) && $directoryArgument !== ''
            ? rtrim($directoryArgument, '/')
            : $this->projectDir . self::DEFAULT_DIRECTORY;

        try {
            $sources = $this->sourceLoader->load($directory);
            $summaries = [];
            $common = $this->commonSettingsReader->read($directory);
            $settings = $this->distributedSettingsReader->read($directory);

            $ratingTournaments = [];
            foreach ($settings->tournaments as $config) {
                $rating = null;
                foreach ($config->ratingIds as $ratingId) {
                    $record = $this->ratingFilesReader->read($directory . self::RATING_DIRECTORY, $ratingId);
                    if ($rating !== null && $rating->questionsPerTour !== $record->questionsPerTour) {
                        throw new UnexpectedValueException($config->name . ': record ' . $ratingId . ' has other questions than ' . $rating->id . '.');
                    }
                    $rating = $rating?->withTeamsOf($record) ?? $record;
                }
                if ($rating === null) {
                    continue;
                }
                $summary = $this->summaryReader->read(
                    $directory . '/' . $settings->summaryFile,
                    $config->summaryTitle,
                    count($rating->questionsPerTour),
                );
                $ratingTournaments[] = $rating;
                $summaries[] = array_map(
                    static fn(SummaryTeamDTO $team): SummaryTeamDTO => new SummaryTeamDTO($config->teamAliases[$team->name] ?? $team->name, $team->tourScores, isset($config->teamAliases[$team->name]) ? $team->name : null),
                    $summary,
                );
            }
            $matches = $this->matchAll($settings, $ratingTournaments, $summaries);

            $players = $this->playerResolver->resolve(
                $this->collectPeople($ratingTournaments, $matches),
                $this->existingPlayerProvider->all(),
                $this->mappingReader->read($directory . '/' . RatingPlayerMappingReader::FILE_NAME),
            );
            $playersReport = $input->getOption('players-report');
            if (is_string($playersReport) && trim($playersReport) !== '') {
                $this->reportPrinter->writePlayersReport(trim($playersReport), $players);
            }

            $squads = $this->existingSquadsProvider->load($common->seasonName);
            $knownTowns = $squads->townByTeam;
            foreach ($this->teamTownResolver->resolveAll($sources->teams->teams) as $town) {
                if (!$town->status->needsDecision() && $town->townName !== null) {
                    $knownTowns[$town->teamName] = $town->townName;
                }
            }
            $ratingTownNames = [];
            foreach ($matches as $match) {
                foreach ($match->teams as $team) {
                    $ratingTownNames[$team->result->townName] = $team->result->townName;
                }
            }

            $plan = $this->planBuilder->build(
                $common,
                $settings,
                $ratingTournaments,
                $matches,
                new TeamNameIndex(
                    $sources->teams,
                    $this->normalizer,
                    $this->teamAliasReader->read($directory . '/' . ImportSourceLoader::TEAM_ALIASES_FILE),
                ),
                $knownTowns,
                $this->townResolver->resolveAll(array_values($ratingTownNames), $directory . '/' . RatingTownResolver::FILE_NAME),
                $this->existingPlayerProvider->all(),
                $squads,
                $players,
            )->withTeamIds($this->teamIdReader->read($directory . '/' . TeamIdReader::FILE_NAME));
        } catch (ParseException | RuntimeException | UnexpectedValueException $ex) {
            $io->error($ex->getMessage());

            return Command::FAILURE;
        }

        $this->reportPrinter->print($io, $settings, $ratingTournaments, $matches, $players);
        $suffix = $dryRun ? ' Nothing was written to the database (dry run).' : ' Nothing was written to the database.';
        if ($this->planReportPrinter->print($io, $plan, $dryRun) > 0) {
            $io->warning('The plan has problems.' . $suffix);

            return Command::FAILURE;
        }
        if ($dryRun) {
            $io->success('Nothing to decide.' . $suffix);

            return Command::SUCCESS;
        }

        try {
            $result = $this->importWriter->write($plan);
        } catch (Throwable $ex) {
            $io->error('The import failed and was rolled back: ' . $ex->getMessage());

            return Command::FAILURE;
        }
        $this->planReportPrinter->printResult($io, $result);
        $io->success('The import is done.');

        return Command::SUCCESS;
    }

    /**
     * The teams are matched twice: the first pass finds the teams that are recognised by points (and names), the second
     * pass uses their ids on rating.chgk.info to tell apart the teams with the same points.
     *
     * @param list<RatingTournamentDTO>  $ratingTournaments
     * @param list<list<SummaryTeamDTO>> $summaries
     *
     * @return list<RatingMatchDTO>
     */
    private function matchAll(DistributedSettingsDTO $settings, array $ratingTournaments, array $summaries): array
    {
        $known = [];
        foreach ([0, 1] as $pass) {
            $matches = [];
            foreach ($settings->tournaments as $index => $config) {
                $matches[] = $this->teamMatcher->match($ratingTournaments[$index], $summaries[$index], $config->name, $known, $config->skipTeams);
            }
            if ($pass === 0) {
                foreach ($matches as $match) {
                    foreach ($match->teams as $team) {
                        $known[$team->summaryName][] = $team->result->teamId;
                    }
                }
            }
        }

        return $matches;
    }

    /**
     * Everyone who is needed: the squads of the teams found in the summary table and the officials of the tournaments.
     *
     * @param list<RatingTournamentDTO> $ratingTournaments
     * @param list<RatingMatchDTO>      $matches
     *
     * @return list<RatingPersonDTO>
     */
    private function collectPeople(array $ratingTournaments, array $matches): array
    {
        $people = [];
        foreach ($ratingTournaments as $index => $rating) {
            foreach ([...$rating->organizers, ...$rating->editors, ...$rating->gameJury, ...$rating->appealJury] as $person) {
                $people[$person->id] = $person;
            }
            foreach ($matches[$index]->teams as $team) {
                foreach ($team->result->members as $member) {
                    $people[$member->person->id] = $member->person;
                }
            }
        }

        return array_values($people);
    }
}
