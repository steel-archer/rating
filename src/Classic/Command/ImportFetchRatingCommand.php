<?php

declare(strict_types=1);

namespace App\Classic\Command;

use App\Classic\Import\RatingApi\RatingApiClient;
use JsonException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use UnexpectedValueException;

#[AsCommand(
    name: 'app:import:fetch-rating',
    description: 'Download tournament metadata and results from api.rating.chgk.info into JSON files',
)]
final class ImportFetchRatingCommand extends Command
{
    private const string DEFAULT_DIRECTORY = '/var/import/rating';

    public function __construct(
        private readonly RatingApiClient $ratingApiClient,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'tournament-ids',
                InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                'Tournament ids on rating.chgk.info (space separated)',
            )
            ->addOption(
                'directory',
                null,
                InputOption::VALUE_REQUIRED,
                'Directory for the JSON files (defaults to var/import/rating in the project)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $tournamentIds = $this->parseTournamentIds($input, $io);
        if ($tournamentIds === null) {
            return Command::FAILURE;
        }

        $directoryOption = $input->getOption('directory');
        $directory = is_string($directoryOption) && $directoryOption !== ''
            ? rtrim($directoryOption, '/')
            : $this->projectDir . self::DEFAULT_DIRECTORY;

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            $io->error('Cannot create directory ' . $directory);

            return Command::FAILURE;
        }

        $failed = [];
        foreach ($tournamentIds as $tournamentId) {
            try {
                $this->fetchTournament($tournamentId, $directory, $io);
            } catch (HttpClientException | JsonException | UnexpectedValueException $ex) {
                $failed[] = $tournamentId;
                $io->error('Tournament ' . $tournamentId . ' failed: ' . $ex->getMessage());
            }
        }

        if ($failed !== []) {
            $io->error('Failed tournaments: ' . implode(', ', $failed));

            return Command::FAILURE;
        }

        $io->success('Downloaded ' . count($tournamentIds) . ' tournament(s) to ' . $directory);

        return Command::SUCCESS;
    }

    /**
     * @return list<positive-int>|null
     */
    private function parseTournamentIds(InputInterface $input, SymfonyStyle $io): ?array
    {
        /** @var list<string> $rawIds */
        $rawIds = $input->getArgument('tournament-ids');

        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = filter_var($rawId, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) {
                $io->error('Tournament id must be a positive integer, got "' . $rawId . '".');

                return null;
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param positive-int $tournamentId
     *
     * @throws HttpClientException
     * @throws JsonException
     * @throws UnexpectedValueException
     */
    private function fetchTournament(int $tournamentId, string $directory, SymfonyStyle $io): void
    {
        $tournament = $this->ratingApiClient->fetchTournament($tournamentId);
        $results = $this->ratingApiClient->fetchResults($tournamentId);

        $this->writeJson($directory . '/' . $tournamentId . '.tournament.json', $tournament);
        $this->writeJson($directory . '/' . $tournamentId . '.results.json', $results);

        $name = $tournament['name'] ?? '?';
        $io->text(sprintf(
            '%d: %s (%d teams)',
            $tournamentId,
            is_scalar($name) ? (string) $name : '?',
            count($results),
        ));
    }

    /**
     * @param string $path
     * @param array<mixed> $data
     *
     * @throws JsonException
     * @throws UnexpectedValueException
     */
    private function writeJson(string $path, array $data): void
    {
        $json = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if (file_put_contents($path, $json . "\n") === false) {
            throw new UnexpectedValueException('Cannot write ' . $path);
        }
    }
}
