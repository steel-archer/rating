<?php

declare(strict_types=1);

namespace App\Classic\Command;

use App\Classic\Import\Check\AnswerCheckRunner;
use App\Classic\Import\Person\PlayerResolutionRunner;
use App\Classic\Import\Plan\ImportPlanBuilder;
use App\Classic\Import\Report\AnswerReportPrinter;
use App\Classic\Import\Report\AnswerReportWriter;
use App\Classic\Import\Report\PlanReportPrinter;
use App\Classic\Import\Report\PlayerReportPrinter;
use App\Classic\Import\Report\TeamReportPrinter;
use App\Classic\Import\Source\ImportSettingsReader;
use App\Classic\Import\Source\ImportSourceLoader;
use App\Classic\Import\Source\TeamIdReader;
use App\Classic\Import\Team\TeamTownResolver;
use App\Classic\Import\Write\ImportWriter;
use Throwable;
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
    description: 'Import historical centralized tournaments into the database (--dry-run only checks and prints the plan)',
)]
final class ImportCentralizedCommand extends Command
{
    private const string DEFAULT_DIRECTORY = '/var/import';

    public function __construct(
        private readonly ImportSourceLoader $sourceLoader,
        private readonly TeamTownResolver $teamTownResolver,
        private readonly TeamReportPrinter $teamReportPrinter,
        private readonly PlayerResolutionRunner $playerResolutionRunner,
        private readonly PlayerReportPrinter $playerReportPrinter,
        private readonly AnswerCheckRunner $answerCheckRunner,
        private readonly AnswerReportPrinter $answerReportPrinter,
        private readonly AnswerReportWriter $answerReportWriter,
        private readonly ImportSettingsReader $settingsReader,
        private readonly ImportPlanBuilder $planBuilder,
        private readonly PlanReportPrinter $planReportPrinter,
        private readonly ImportWriter $importWriter,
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
                'people',
                null,
                InputOption::VALUE_OPTIONAL,
                'List the resolved people whose name contains the text (all people when no text is given)',
                false,
            )
            ->addOption(
                'report',
                null,
                InputOption::VALUE_REQUIRED,
                'Write the full check of answers and results into this Markdown file',
            )
            ->addOption(
                'update',
                null,
                InputOption::VALUE_NONE,
                'Run again over tournaments that are already imported (they are overwritten from the files)',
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
            $players = $this->playerResolutionRunner->run($sources, $directory);
            $checks = $this->answerCheckRunner->run($sources);
            $reportPath = $input->getOption('report');
            if (is_string($reportPath) && trim($reportPath) !== '') {
                $this->answerReportWriter->write(trim($reportPath), $checks);
            }
        } catch (ParseException | RuntimeException | UnexpectedValueException $ex) {
            $io->error($ex->getMessage());

            return Command::FAILURE;
        }

        $towns = $this->teamTownResolver->resolveAll($sources->teams->teams);
        $unresolved = $this->teamReportPrinter->print($io, $sources->teams, $towns);
        $unresolved += $this->playerReportPrinter->print($io, $players);
        $unresolved += $this->answerReportPrinter->print($io, $checks);
        $peopleQuery = $input->getOption('people');
        if ($peopleQuery !== false) {
            $this->playerReportPrinter->printPeople($io, $players, is_string($peopleQuery) ? $peopleQuery : '');
        }
        $suffix = $dryRun ? ' Nothing was written to the database (dry run).' : ' Nothing was written to the database.';
        if ($unresolved > 0) {
            $io->warning($unresolved . ' item(s) wait for a decision.' . $suffix);

            return Command::FAILURE;
        }

        $canPlan = array_filter($checks, static fn($check): bool => $check->skipNote !== null) === [];
        if (!$canPlan) {
            if (!$dryRun) {
                $io->error('Some tournaments have no "questions_per_tour" in tournaments.yaml, they cannot be imported.');

                return Command::FAILURE;
            }
            $io->success('Nothing to decide (the plan of the import was not built: no "questions_per_tour").' . $suffix);

            return Command::SUCCESS;
        }

        try {
            $plan = $this->planBuilder->build(
                $this->settingsReader->read($directory),
                $sources,
                $players,
                $checks,
                $towns,
            )->withTeamIds($this->teamIdReader->read($directory . '/' . TeamIdReader::FILE_NAME));
        } catch (ParseException | RuntimeException | UnexpectedValueException $ex) {
            $io->error($ex->getMessage());

            return Command::FAILURE;
        }
        if ($this->planReportPrinter->print($io, $plan, $dryRun) > 0) {
            $io->warning('The plan has problems.' . $suffix);

            return Command::FAILURE;
        }
        if ($dryRun) {
            $io->success('Nothing to decide. Nothing was written to the database (dry run).');

            return Command::SUCCESS;
        }

        try {
            $result = $this->importWriter->write($plan, (bool) $input->getOption('update'));
        } catch (Throwable $ex) {
            $io->error('The import failed and was rolled back: ' . $ex->getMessage());

            return Command::FAILURE;
        }
        $this->planReportPrinter->printResult($io, $result);
        $io->success('The import is done.');

        return Command::SUCCESS;
    }
}
