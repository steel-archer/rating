<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Plan;

use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Import\DTO\ImportPlanDTO;
use App\Classic\Import\DTO\ImportSettingsDTO;
use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlannedTeamPlayerDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\DTO\ResolvedPlayerDTO;
use App\Classic\Import\DTO\TeamAnswersDTO;
use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\DTO\TeamScoreDTO;
use App\Classic\Import\DTO\TeamTownDTO;
use App\Classic\Import\DTO\TournamentCheckDTO;
use App\Classic\Import\DTO\TournamentDetailsDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Enum\TeamTownStatus;
use App\Classic\Import\Person\PersonNameCleaner;
use App\Classic\Import\Plan\ImportPlanBuilder;
use App\Classic\Import\Text\ImportTextNormalizer;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class ImportPlanBuilderTest extends TestCase
{
    private const string FIRST = 'Перший';
    private const string SECOND = 'Другий';
    private const string THIRD = 'Третій';
    private const string FOURTH = 'Четвертий';

    /**
     * Teams A and B play three tournaments. The squad of every team for the season follows the
     * base squad lists first, then the team the player played the most for (the latest tournament
     * breaks a tie), and a player with a single tournament stays out of every squad.
     */
    public function testBaseSquadRule(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => [
                    'A' => ['Один Олег', 'Два Ігор', 'Гість Гнат'],
                    'B' => ['Три Тарас'],
                ],
                self::SECOND => [
                    'A' => ['Один Олег', 'Два Ігор'],
                    'B' => ['Три Тарас', 'Гість Гнат'],
                ],
                self::THIRD => [
                    'A' => ['Один Олег', 'Два Ігор'],
                    'B' => ['Три Тарас', 'Нічийний Нестор'],
                ],
            ],
            baseSquads: ['B' => ['Три Тарас', 'Два Ігор']],
        );

        self::assertSame([], $plan->problems);
        $squads = $this->squadsByTeam($plan);
        // "Два Ігор" is listed in the base squad of B although he played for A.
        self::assertSame(['Два Ігор', 'Три Тарас'], $squads['B']);
        // "Один Олег" played three times for A, "Гість Гнат" once for A and once for B (the latest wins) but only
        // one tournament for B, so he is not in a squad. "Нічийний Нестор" played once.
        self::assertSame(['Один Олег'], $squads['A']);

        $legionaries = [];
        foreach ($plan->tournaments[0]->teams as $team) {
            foreach ($team->members as $member) {
                $legionaries[$team->teamName][$this->nameOf($plan, $member->playerKey)] = $member->isLegionary;
            }
        }
        self::assertSame(
            ['Один Олег' => false, 'Два Ігор' => true, 'Гість Гнат' => true],
            $legionaries['A'],
        );
        self::assertSame(['Три Тарас' => false], $legionaries['B']);
    }

    public function testTieIsBrokenByTheLatestTournament(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => ['A' => ['Гість Гнат']],
                self::SECOND => ['A' => ['Гість Гнат']],
                self::THIRD => ['B' => ['Гість Гнат']],
                self::FOURTH => ['B' => ['Гість Гнат']],
            ],
            baseSquads: [],
        );

        // Two tournaments for each team: the latest one decides.
        self::assertSame(['B' => ['Гість Гнат']], $this->squadsByTeam($plan));
    }

    public function testMostPlayedTeamWins(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => ['A' => ['Гість Гнат']],
                self::SECOND => ['A' => ['Гість Гнат']],
                self::THIRD => ['B' => ['Гість Гнат']],
            ],
            baseSquads: [],
        );

        self::assertSame(['A' => ['Гість Гнат']], $this->squadsByTeam($plan));
    }

    public function testCaptainOfTheNewestGameSquadAndOfTheBaseSquadList(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => ['A' => ['Один Олег', 'Два Ігор']],
                self::SECOND => ['A' => ['Два Ігор', 'Один Олег']],
                self::THIRD => ['A' => ['Два Ігор', 'Один Олег'], 'B' => ['Три Тарас']],
            ],
            baseSquads: ['B' => ['Три Тарас']],
        );

        $captains = [];
        foreach ($plan->teamPlayers as $teamPlayer) {
            if ($teamPlayer->isCaptain) {
                $captains[$teamPlayer->teamName] = $this->nameOf($plan, $teamPlayer->playerKey);
            }
        }
        ksort($captains);
        // The first person of a squad is its captain: the newest squad of A is led by "Два Ігор".
        self::assertSame(['A' => 'Два Ігор', 'B' => 'Три Тарас'], $captains);
    }

    public function testJoinDateIsTheFirstTournamentOfThePlayerInTheTeam(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => ['A' => ['Один Олег']],
                self::SECOND => ['A' => ['Один Олег', 'Два Ігор']],
                self::THIRD => ['A' => ['Один Олег', 'Два Ігор']],
            ],
            baseSquads: ['A' => ['Три Тарас']],
        );

        $dates = [];
        foreach ($plan->teamPlayers as $teamPlayer) {
            $dates[$this->nameOf($plan, $teamPlayer->playerKey)] = $teamPlayer->joinedAt->format('Y-m-d');
        }
        ksort($dates);
        self::assertSame(
            // "Три Тарас" never played: the date of the first tournament of the team.
            ['Два Ігор' => '2026-02-02', 'Один Олег' => '2026-01-01', 'Три Тарас' => '2026-01-01'],
            $dates,
        );
    }

    public function testProblems(): void
    {
        $plan = $this->build(
            gameSquads: [
                self::FIRST => ['A' => ['Один Олег'], 'B' => ['Один Олег']],
                self::SECOND => [],
                self::THIRD => [],
            ],
            baseSquads: ['A' => ['Два Ігор'], 'B' => ['Два Ігор']],
        );

        self::assertSame(
            [
                'Перший: Один Олег is in the squads of two teams (A, B).',
                'Base squads: Два Ігор is in two base squads (A, B).',
            ],
            $plan->problems,
        );
    }

    /**
     * @param array<string, array<string, list<string>>> $gameSquads tournament => team => names (the first one is the captain)
     * @param array<string, list<string>>                $baseSquads team => names (the first one is the captain)
     */
    private function build(array $gameSquads, array $baseSquads): ImportPlanDTO
    {
        $names = [];
        $mentions = [];
        foreach ($gameSquads as $tournament => $teams) {
            foreach ($teams as $team => $people) {
                foreach ($people as $index => $person) {
                    $names[$person][$team] = true;
                    $mentions[] = new PersonMentionDTO(
                        $person,
                        $team,
                        $index === 0 ? MentionRole::Captain : MentionRole::Player,
                        $tournament . ' (склад на гру)',
                    );
                }
            }
        }
        foreach ($baseSquads as $team => $people) {
            foreach ($people as $index => $person) {
                $names[$person][$team] = true;
                $mentions[] = new PersonMentionDTO(
                    $person,
                    $team,
                    $index === 0 ? MentionRole::Captain : MentionRole::Player,
                    'базові склади',
                );
            }
        }
        $names['Власник Влад'] = [];
        $mentions[] = new PersonMentionDTO('Власник Влад', null, MentionRole::Official, 'власник');

        $players = [];
        foreach ($names as $person => $teams) {
            [$lastName, $firstName] = explode(' ', (string) $person);
            $players[] = new ResolvedPlayerDTO(
                new PersonNameDTO($lastName, $firstName, null),
                null,
                [(string) $person],
                array_map('strval', array_keys($teams)),
                [],
                1,
            );
        }

        $tournamentNames = array_keys($gameSquads);
        $details = [];
        $checks = [];
        foreach ($tournamentNames as $number => $name) {
            $start = new DateTimeImmutable('2026-01-01 14:00')->modify('+' . ($number * 32) . ' days');
            $details[] = new TournamentDetailsDTO(
                (string) $name,
                TournamentFormat::Centralized,
                TournamentOnlineMode::Online,
                [1],
                [],
                $start,
                $start,
                'Власник Влад',
                [],
                [],
                [],
                [],
                null,
                null,
                null,
            );
            $answers = [];
            $scores = [];
            foreach (array_keys($gameSquads[$name]) as $team) {
                $answers[] = new TeamAnswersDTO((string) $team, [1 => true]);
                $scores[] = new TeamScoreDTO((string) $team, 1);
            }
            $checks[] = new TournamentCheckDTO((string) $name, 1, 1, 0, $scores, [], null, [], [], $answers);
        }

        $settings = new ImportSettingsDTO('2025-2026', 'Ліга', 'Онлайн', 'Власник Влад', [], $details);
        $towns = [
            new TeamTownDTO('A', TeamTownStatus::Resolved, 'Київ', []),
            new TeamTownDTO('B', TeamTownStatus::Resolved, 'Львів', []),
        ];

        return new ImportPlanBuilder(new PersonNameCleaner(new ImportTextNormalizer()), new ImportTextNormalizer())->build(
            $settings,
            new ImportSourcesDTO([], new TeamResolutionDTO([], []), $mentions),
            new PlayerResolutionDTO($players, [], [], count($mentions)),
            $checks,
            $towns,
        );
    }

    /**
     * @return array<string, list<string>> team => sorted names of its squad
     */
    private function squadsByTeam(ImportPlanDTO $plan): array
    {
        $squads = [];
        foreach ($plan->teamPlayers as $teamPlayer) {
            /** @var PlannedTeamPlayerDTO $teamPlayer */
            $squads[$teamPlayer->teamName][] = $this->nameOf($plan, $teamPlayer->playerKey);
        }
        array_walk($squads, static function (array &$names): void {
            sort($names);
        });

        return $squads;
    }

    private function nameOf(ImportPlanDTO $plan, int $key): string
    {
        return $plan->players[$key]->name->lastName . ' ' . $plan->players[$key]->name->firstName;
    }
}
