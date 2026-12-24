<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Command;

use App\Classic\Entity\SessionClaim;
use App\Classic\Entity\Team;
use App\Classic\Entity\TeamPlayer;
use App\Classic\Entity\TeamPlayerTransfer;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentOfficial;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Entity\TournamentSessionTeamPlayer;
use App\Classic\Enum\TeamPlayerTransferType;
use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Enum\TournamentStatus;
use App\Common\Entity\Player;
use App\Tests\FixturesTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Random\RandomException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class ImportDistributedCommandTest extends KernelTestCase
{
    use FixturesTrait;

    private string $directory;

    /**
     * @throws RandomException
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/rating-import-distributed-' . bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->directory . '/rating');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @throws JsonException
     */
    public function testImportWritesTournamentsFromRatingAndRepeatsWithoutDuplicates(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeFiles();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $dryRun = $this->runImport(['--dry-run' => true, '--players-report' => $this->directory . '/players.csv']);
        self::assertSame(Command::SUCCESS, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertSame(0, $entityManager->getRepository(Tournament::class)->count([]));
        $report = (string) file_get_contents($this->directory . '/players.csv');
        self::assertStringContainsString(',database,', $report);
        self::assertStringContainsString('new, translated', $report);

        $import = $this->runImport([]);
        self::assertSame(Command::SUCCESS, $import->getStatusCode(), $import->getDisplay());
        $counts = $this->countRecords($entityManager);
        $entityManager->clear();

        $tournaments = $entityManager->getRepository(Tournament::class)->findBy([], ['startedAt' => 'ASC']);
        self::assertCount(2, $tournaments);
        [$first, $second] = $tournaments;
        self::assertSame('Турнір А', $first->getName());
        self::assertSame(TournamentFormat::Distributed, $first->getFormat());
        self::assertSame(TournamentOnlineMode::Mixed, $first->getOnlineMode());
        self::assertSame(TournamentStatus::Published, $first->getStatus());
        self::assertSame([2, 2], $first->getQuestionsPerTourMap());
        // The difficulty is not imported even though the website knows it.
        self::assertNull($first->getTrueDl());
        self::assertNull($first->getDifficulty());
        self::assertSame('2025-2026', $first->getSeason()?->getName());
        self::assertTrue($first->isFrozen());
        self::assertFalse($first->isSubmissionOpen());
        self::assertFalse($first->isRegistrationOpen());
        self::assertFalse($first->isAppealOpen());
        self::assertSame('Коцюбинський', $first->getCreatedBy()?->getLastName());

        $session = $entityManager->getRepository(TournamentSession::class)->findOneBy(['tournament' => $first]);
        self::assertNotNull($session);
        self::assertSame(2, $session->getEstimatedTeams());
        self::assertSame('Франко', $session->getHost()->getLastName());
        self::assertSame($first->getStartedAt()?->format('Y-m-d'), $session->getPlayedAt()?->format('Y-m-d'));

        $roles = array_map(
            static fn(TournamentOfficial $official): string => $official->getRole()->value . ':' . $official->getPlayer()->getLastName(),
            $entityManager->getRepository(TournamentOfficial::class)->findBy(['tournament' => $first]),
        );
        self::assertSame(['organizer:Мельник'], $roles);

        // Only the Ukrainian teams of the summary table are imported (the foreign team is not).
        $teamNames = array_map(
            static fn(TournamentSessionTeam $sessionTeam): string => $sessionTeam->getTeam()->getName(),
            $entityManager->getRepository(TournamentSessionTeam::class)->findBy(['tournamentSession' => $session]),
        );
        sort($teamNames);
        self::assertSame(['Мінус один', 'Номер 6'], $teamNames);

        $team = $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Мінус один']);
        self::assertSame('Київ', $team?->getTown()->getName());
        $sessionTeam = $entityManager->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $session, 'team' => $team]);
        self::assertNotNull($sessionTeam);
        self::assertSame(2, $sessionTeam->getScore());
        $answers = $entityManager->getRepository(TournamentSessionTeamAnswer::class)->findBy(['tournamentSessionTeam' => $sessionTeam], ['questionNumber' => 'ASC']);
        self::assertSame(
            [[1, true, false], [2, false, true], [3, false, false], [4, true, false]],
            array_map(
                static fn(TournamentSessionTeamAnswer $answer): array => [$answer->getQuestionNumber(), $answer->isCorrect(), $answer->isQuestionRemoved()],
                $answers,
            ),
        );

        // Two tournaments of the team: both players are in its squad, the player of one tournament is a legionary.
        $squad = array_map(
            static fn(TeamPlayer $teamPlayer): string => $teamPlayer->getPlayer()->getLastName(),
            $entityManager->getRepository(TeamPlayer::class)->findBy(['team' => $team]),
        );
        sort($squad);
        self::assertSame(['Новак', 'Шевченко'], $squad);
        self::assertCount(2, $entityManager->getRepository(TeamPlayerTransfer::class)->findBy(['team' => $team]));
        // The captain of the latest tournament is the captain of the new squad.
        $captains = array_map(
            static fn(TeamPlayer $teamPlayer): string => $teamPlayer->getPlayer()->getLastName(),
            array_filter($entityManager->getRepository(TeamPlayer::class)->findBy(['team' => $team]), static fn(TeamPlayer $teamPlayer): bool => $teamPlayer->isCaptain()),
        );
        self::assertSame(['Шевченко'], array_values($captains));
        // The claims are dated by the tournament, not by the day of the import.
        $claim = $entityManager->getRepository(SessionClaim::class)->findOneBy(['session' => $session]);
        self::assertSame($first->getStartedAt()?->format('Y-m-d'), $claim?->getCreatedAt()->format('Y-m-d'));
        self::assertSame($first->getEndedAt()?->format('Y-m-d'), $claim->getResolvedAt()?->format('Y-m-d'));
        $flags = [];
        foreach ($entityManager->getRepository(TournamentSessionTeamPlayer::class)->findBy(['tournamentSessionTeam' => $sessionTeam]) as $member) {
            $flags[$member->getPlayer()->getLastName()] = [$member->isCaptain(), $member->isLegionary()];
        }
        ksort($flags);
        self::assertSame(['Новак' => [false, false], 'Шевченко' => [true, false]], $flags);

        $otherTeam = $entityManager->getRepository(Team::class)->findOneBy(['name' => 'Номер 6']);
        $otherSessionTeam = $entityManager->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $session, 'team' => $otherTeam]);
        $legionary = $entityManager->getRepository(TournamentSessionTeamPlayer::class)->findOneBy(['tournamentSessionTeam' => $otherSessionTeam]);
        self::assertSame('Гончаренко', $legionary?->getPlayer()->getLastName());
        self::assertTrue($legionary->isLegionary());
        self::assertCount(0, $entityManager->getRepository(TeamPlayer::class)->findBy(['team' => $otherTeam]));

        // New people are created with the Ukrainian spelling and the town of the team.
        $newcomer = $entityManager->getRepository(Player::class)->findOneBy(['lastName' => 'Новак']);
        self::assertSame('Петро', $newcomer?->getFirstName());
        self::assertSame('Іванович', $newcomer->getPatronymic());
        self::assertSame('Київ', $newcomer->getTown()?->getName());

        self::assertSame('Турнір Б', $second->getName());
        $secondSession = $entityManager->getRepository(TournamentSession::class)->findOneBy(['tournament' => $second]);
        self::assertSame(1, $secondSession?->getEstimatedTeams());
        // A name of the summary table replaced by the name of the team stays as the one-time name.
        $secondSessionTeam = $entityManager->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $secondSession]);
        self::assertSame('Мінус один', $secondSessionTeam?->getTeam()->getName());
        self::assertSame('Мінус 1', $secondSessionTeam->getOneTimeName());
        self::assertNull($sessionTeam->getOneTimeName());

        // The import runs once: a second run is refused unless it is asked for on purpose.
        $entityManager->clear();
        $refused = $this->runImport([]);
        self::assertSame(Command::FAILURE, $refused->getStatusCode(), $refused->getDisplay());
        self::assertSame($counts, $this->countRecords($entityManager));

        // The second run with --update changes nothing.
        $repeat = $this->runImport(['--update' => true]);
        self::assertSame(Command::SUCCESS, $repeat->getStatusCode(), $repeat->getDisplay());
        self::assertSame($counts, $this->countRecords($entityManager));
    }

    /**
     * @throws JsonException
     */
    public function testJoinDatesAreMovedBackToTheFirstTournamentOfThePlayer(): void
    {
        self::bootKernel();
        $objects = self::loadFixtures(['Entity/base.yaml']);
        $this->writeFiles();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // The player is already in the squad of the team, he joined later than the first imported tournament.
        $team = new Team();
        $team->setName('Мінус один');
        $team->setTown($objects['town_kyiv']);
        $entityManager->persist($team);
        $teamPlayer = new TeamPlayer();
        $teamPlayer->setTeam($team);
        $teamPlayer->setPlayer($objects['player_shevchenko']);
        $teamPlayer->setSeason($objects['season_current']);
        $teamPlayer->setIsCaptain(true);
        $entityManager->persist($teamPlayer);
        $transfer = new TeamPlayerTransfer();
        $transfer->setPlayer($objects['player_shevchenko']);
        $transfer->setTeam($team);
        $transfer->setSeason($objects['season_current']);
        $transfer->setType(TeamPlayerTransferType::Joined);
        $transfer->setDate(new DateTimeImmutable('-1 month'));
        $entityManager->persist($transfer);
        $entityManager->flush();
        $transferId = $transfer->getId();
        $entityManager->clear();

        $result = $this->runImport([]);

        self::assertSame(Command::SUCCESS, $result->getStatusCode(), $result->getDisplay());
        $transfer = $entityManager->getRepository(TeamPlayerTransfer::class)->find($transferId);
        self::assertSame(new DateTimeImmutable('-3 months')->format('Y-m-d'), $transfer?->getDate()->format('Y-m-d'));
        $teamPlayer = $entityManager->getRepository(TeamPlayer::class)->findOneBy(['player' => $objects['player_shevchenko']->getId()]);
        self::assertTrue($teamPlayer?->isCaptain());
    }

    /**
     * @throws JsonException
     */
    public function testImportIsRefusedWhenATownIsNotInTheDirectory(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeFiles();
        unlink($this->directory . '/town-aliases.csv');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $result = $this->runImport([]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('town-aliases.csv', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
        self::assertSame(0, $entityManager->getRepository(Tournament::class)->count([]));
    }

    /**
     * @throws JsonException
     */
    public function testSummaryFileOutsideTheImportDirectoryIsRejected(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeFiles();
        file_put_contents(
            $this->directory . '/tournaments.yaml',
            str_replace('summary_file: sheet2.csv', 'summary_file: ../sheet2.csv', (string) file_get_contents($this->directory . '/tournaments.yaml')),
        );

        $result = $this->runImport(['--dry-run' => true]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('must be relative and stay inside the import directory', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
    }

    /**
     * @throws JsonException
     */
    public function testImportIsRefusedWhenAFileOfTheTournamentIsMissing(): void
    {
        self::bootKernel();
        self::loadFixtures(['Entity/base.yaml']);
        $this->writeFiles();
        unlink($this->directory . '/rating/103.results.json');

        $result = $this->runImport(['--dry-run' => true]);

        self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('app:import:fetch-rating', (string) preg_replace('/\s+/', ' ', $result->getDisplay()));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runImport(array $options): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:import:distributed'));
        $tester->execute(['directory' => $this->directory] + $options);

        return $tester;
    }

    /**
     * @return array<string, int>
     */
    private function countRecords(EntityManagerInterface $entityManager): array
    {
        $counts = [];
        $classes = [
            Player::class,
            Team::class,
            Tournament::class,
            TournamentSession::class,
            TournamentSessionTeam::class,
            TournamentSessionTeamAnswer::class,
            TournamentSessionTeamPlayer::class,
            TournamentOfficial::class,
            TeamPlayer::class,
            TeamPlayerTransfer::class,
        ];
        foreach ($classes as $class) {
            $counts[$class] = $entityManager->getRepository($class)->count([]);
        }

        return $counts;
    }

    /**
     * Two tournaments of two tours with two questions. "Турнір А" is made of two records of the website
     * (103 is "Турнір Б"). "Мінус один" plays both, "Номер 6" only the first one.
     *
     * @throws JsonException
     */
    private function writeFiles(): void
    {
        $firstStart = new DateTimeImmutable('-3 months')->format('Y-m-d');
        $firstEnd = new DateTimeImmutable('-3 months +10 days')->format('Y-m-d');
        $secondStart = new DateTimeImmutable('-2 months')->format('Y-m-d');
        $secondEnd = new DateTimeImmutable('-2 months +10 days')->format('Y-m-d');
        $yaml = <<<YAML
            season: '2025-2026'
            venue:
                name: 'Тестова ліга'
                town: 'Онлайн'
            owner: 'Коцюбинський Михайло Михайлович'
            venue_representatives: ['Коцюбинський Михайло Михайлович']
            tournaments:
                -   name: 'Очний турнір'
                    files:
                        answers_file: answers.csv
                    squads_file: squads.csv
                    results_file: results.csv
                    format: centralized
                    online_mode: online
                    tours_count: 1
                    questions_per_tour: [1]
                    started_at: '{$firstStart} 14:00'
                    ended_at: '{$firstEnd}'
                    host: 'Франко Іван Якович'
            distributed:
                host: 'Франко Іван Якович'
                summary_file: sheet2.csv
                tournaments:
                    -   name: 'Турнір А'
                        rating_ids: [101, 102]
                        summary_title: 'Турнір А'
                        started_at: '{$firstStart}'
                        ended_at: '{$firstEnd}'
                    -   name: 'Турнір Б'
                        rating_ids: [103]
                        summary_title: 'Турнір Б'
                        team_aliases:
                            'Мінус 1': 'Мінус один'
                        started_at: '{$secondStart}'
                        ended_at: '{$secondEnd}'
            YAML;
        file_put_contents($this->directory . '/tournaments.yaml', $yaml);
        file_put_contents($this->directory . '/answers.csv', "team_no,team,city,tour,question,correct\n1,Мінус один,Київ,1,1,1\n");
        file_put_contents($this->directory . '/results.csv', "№,Команда,Місто,1 тур,Сума\n1,Мінус один,Київ,1,1\n");
        file_put_contents($this->directory . '/squads.csv', "Назва команди,ПІБ капітана\nМінус один,Шевченко Тарас Григорович\n");
        // The summary table writes the name of the team differently from the other data: team-aliases.csv knows it.
        file_put_contents($this->directory . '/team-aliases.csv', "alias,canonical\nНомер шість,Номер 6\n");
        file_put_contents($this->directory . '/town-aliases.csv', "alias,town\nКиев,Київ\n");
        file_put_contents(
            $this->directory . '/sheet2.csv',
            "Команда,Топ 9 ТО,Всього ТО,Турнір А,,,,,Турнір Б,,,,\n"
            . ",,,Тур 1,Тур 2,Сума,Місце,ТО,Тур 1,Тур 2,Сума,Місце,ТО\n"
            . "Мінус один,10,10,1,1,2,1,5,–,–,–,–,–\n"
            . "Мінус 1,10,10,–,–,–,–,–,2,0,2,1,5\n"
            . "Номер шість,10,10,0,2,2,2,4,–,–,–,–,–\n",
        );

        $person = static fn(int $id, string $surname, string $name, string $patronymic): array => [
            'id' => $id,
            'surname' => $surname,
            'name' => $name,
            'patronymic' => $patronymic,
        ];
        $row = static fn(int $id, string $name, string $mask, array $members): array => [
            'team' => ['id' => $id, 'name' => $name, 'town' => ['id' => 1, 'name' => $id === 9 ? 'Berlin' : 'Киев']],
            'mask' => $mask,
            'teamMembers' => $members,
        ];
        $shevchenko = ['player' => $person(1, 'Шевченко', 'Тарас', 'Григорьевич'), 'captain' => true];
        $novak = ['player' => $person(2, 'Новак', 'Пётр', 'Иванович'), 'captain' => false];
        $honcharenko = ['player' => $person(3, 'Гончаренко', 'Мария', 'Ивановна'), 'captain' => true];
        $tournament = static fn(array $organizers): array => [
            'questionQty' => ['1' => 2, '2' => 2],
            'trueDL' => 3.5,
            'orgcommittee' => $organizers,
            'editors' => [],
            'gameJury' => [],
            'appealJury' => [],
        ];
        $files = [
            '101' => [$tournament([$person(4, 'Мельник', 'Андрей', 'Петрович')]), [
                $row(1, 'Мінус один', '1X01', [$shevchenko, $novak]),
                $row(9, 'Foreign team', '1111', []),
            ]],
            '102' => [$tournament([]), [$row(2, 'Номер 6', '0011', [$honcharenko])]],
            '103' => [$tournament([]), [$row(1, 'Мінус один', '1100', [$shevchenko, $novak])]],
        ];
        foreach ($files as $id => [$tournamentData, $results]) {
            file_put_contents($this->directory . '/rating/' . $id . '.tournament.json', json_encode($tournamentData, JSON_THROW_ON_ERROR));
            file_put_contents($this->directory . '/rating/' . $id . '.results.json', json_encode($results, JSON_THROW_ON_ERROR));
        }
    }
}
