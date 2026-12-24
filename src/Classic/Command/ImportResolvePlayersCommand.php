<?php

declare(strict_types=1);

namespace App\Classic\Command;

use App\Classic\Import\Dialog\PlayerDecisionDialog;
use App\Classic\Import\Source\ImportSourceLoader;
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
    name: 'app:import:resolve-players',
    description: 'Dialog: answer the questions about people of the import sources, answers go to player-mapping.csv',
)]
final class ImportResolvePlayersCommand extends Command
{
    private const string DEFAULT_DIRECTORY = '/var/import';

    public function __construct(
        private readonly ImportSourceLoader $sourceLoader,
        private readonly PlayerDecisionDialog $dialog,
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
                'check-guessed',
                null,
                InputOption::VALUE_NONE,
                'Afterwards also confirm the names whose word order was only guessed by the endings',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->isInteractive()) {
            $io->error('The dialog needs an interactive terminal (do not use --no-interaction).');

            return Command::FAILURE;
        }

        $directoryArgument = $input->getArgument('directory');
        $directory = is_string($directoryArgument) && $directoryArgument !== ''
            ? rtrim($directoryArgument, '/')
            : $this->projectDir . self::DEFAULT_DIRECTORY;

        try {
            $result = $this->dialog->run(
                $io,
                $this->sourceLoader->load($directory),
                $directory,
                (bool) $input->getOption('check-guessed'),
            );
        } catch (ParseException | RuntimeException | UnexpectedValueException $ex) {
            $io->error($ex->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Відповідей записано: %d. Пропущено: %d.%s',
            $result->answered,
            $result->skipped,
            $result->stoppedByUser ? ' Діалог перервано, можна продовжити пізніше.' : '',
        ));
        $io->text('Перевірити результат: php bin/console app:import:centralized --dry-run');

        return $result->skipped > 0 || $result->stoppedByUser ? Command::FAILURE : Command::SUCCESS;
    }
}
