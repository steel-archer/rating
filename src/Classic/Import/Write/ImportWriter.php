<?php

declare(strict_types=1);

namespace App\Classic\Import\Write;

use App\Classic\Entity\SessionClaim;
use App\Classic\Entity\Team;
use App\Classic\Entity\TeamPlayer;
use App\Classic\Entity\TeamPlayerTransfer;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentModerationClaim;
use App\Classic\Entity\TournamentOfficial;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionHostHistory;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Entity\TournamentSessionTeamPlayer;
use App\Classic\Enum\SessionClaimStatus;
use App\Classic\Enum\TeamPlayerTransferType;
use App\Classic\Enum\TournamentModerationStatus;
use App\Classic\Enum\TournamentOfficialRole;
use App\Classic\Enum\TournamentStatus;
use App\Classic\Import\DTO\ImportPlanDTO;
use App\Classic\Import\DTO\ImportResultDTO;
use App\Classic\Import\DTO\PlannedPlayerDTO;
use App\Classic\Import\DTO\PlannedSessionTeamDTO;
use App\Classic\Import\DTO\PlannedTournamentDTO;
use App\Common\Entity\Player;
use App\Common\Entity\Season;
use App\Common\Entity\Town;
use App\Common\Entity\Venue;
use App\Common\Entity\VenueRepresentative;
use App\Common\Enum\CacheTag;
use App\Common\Helper\NameNormalizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\InvalidArgumentException;
use RuntimeException;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

/**
 * Writes an import plan into the database in one transaction. Every record is looked up
 * by its natural key first, so a second run updates and does not duplicate. Nothing is
 * deleted: people and answers that are in the database but not in the plan stay.
 */
final class ImportWriter
{
    /**
     * @var array<string, int>
     */
    private array $created = [];

    /**
     * @var array<string, int>
     */
    private array $updated = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * @var array<int, Player> players by plan key
     */
    private array $players = [];

    /**
     * @var array<string, Team> teams by name
     */
    private array $teams = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     * @throws Throwable
     */
    public function write(ImportPlanDTO $plan, bool $update = false): ImportResultDTO
    {
        $this->created = [];
        $this->updated = [];
        $this->warnings = [];
        $this->players = [];
        $this->teams = [];

        if ($plan->problems !== []) {
            throw new RuntimeException('The plan has problems, nothing is written.');
        }

        if (!$update) {
            foreach ($plan->tournaments as $tournament) {
                $exists = $this->em->getRepository(Tournament::class)->findOneBy([
                    'name' => $tournament->details->name,
                    'startedAt' => $tournament->details->startedAt,
                ]);
                if ($exists !== null) {
                    throw new RuntimeException(
                        'The tournament "' . $tournament->details->name . '" is already in the database. '
                        . 'The import runs once: a second run would overwrite what people changed since. Use --update on purpose.',
                    );
                }
            }
        }

        $this->em->wrapInTransaction(function () use ($plan): void {
            $season = $this->em->getRepository(Season::class)->findOneBy(['name' => $plan->settings->seasonName])
                ?? throw new RuntimeException('Season not found: ' . $plan->settings->seasonName);
            $this->writePlayers($plan);
            $owner = $this->players[$plan->ownerKey];
            $venue = $this->writeVenue($plan, $owner);
            $this->writeTeams($plan);
            foreach ($plan->tournaments as $tournament) {
                $this->writeTournament($plan, $tournament, $season, $venue, $owner);
            }
            $this->writeTeamPlayers($plan, $season);
            $this->alignJoinDates($season);
            $this->em->flush();
        });

        $this->invalidateCache($plan);

        return new ImportResultDTO($this->created, $this->updated, $this->warnings);
    }

    private function writePlayers(ImportPlanDTO $plan): void
    {
        foreach ($plan->players as $planned) {
            $player = $planned->existingId === null ? null : $this->em->find(Player::class, $planned->existingId);
            if ($planned->existingId !== null && $player === null) {
                throw new RuntimeException('Player ' . $planned->existingId . ' is not in the database.');
            }
            if ($player === null) {
                $player = new Player();
                $this->applyName($player, $planned, true);
                $player->setTown($this->findTown($planned->townName));
                $this->em->persist($player);
                $this->count($this->created, 'players');
            } elseif ($planned->correctsExisting && $this->applyName($player, $planned)) {
                $this->count($this->updated, 'players');
            }
            $this->players[$planned->key] = $player;
        }
        $this->em->flush();
    }

    /**
     * @return bool whether the name changed
     */
    private function applyName(Player $player, PlannedPlayerDTO $planned, bool $isNew = false): bool
    {
        $lastName = NameNormalizer::normalizeApostrophes($planned->name->lastName) ?? '';
        $firstName = NameNormalizer::normalizeApostrophes($planned->name->firstName) ?? '';
        $patronymic = NameNormalizer::normalizeApostrophes($planned->name->patronymic);
        $changed = $isNew
            || $player->getLastName() !== $lastName
            || $player->getFirstName() !== $firstName
            || $player->getPatronymic() !== $patronymic;
        $player->setLastName($lastName);
        $player->setFirstName($firstName);
        $player->setPatronymic($patronymic);

        return $changed;
    }

    private function writeVenue(ImportPlanDTO $plan, Player $owner): Venue
    {
        $settings = $plan->settings;
        $town = $this->findTown($settings->venueTownName)
            ?? throw new RuntimeException('Town not found: ' . $settings->venueTownName);
        $venue = $this->em->getRepository(Venue::class)->findOneBy(['name' => $settings->venueName, 'town' => $town]);
        if ($venue === null) {
            $venue = new Venue();
            $venue->setName($settings->venueName);
            $venue->setTown($town);
            $venue->setCreatedBy($owner);
            $venue->setIsOnline(true);
            $venue->setIsApproved(true);
            $this->em->persist($venue);
            $this->count($this->created, 'venues');
        }
        foreach ($plan->venueRepresentativeKeys as $key) {
            $player = $this->players[$key];
            if ($this->em->getRepository(VenueRepresentative::class)->findOneBy(['venue' => $venue, 'player' => $player]) !== null) {
                continue;
            }
            $representative = new VenueRepresentative();
            $representative->setVenue($venue);
            $representative->setPlayer($player);
            $this->em->persist($representative);
            $this->count($this->created, 'venue representatives');
        }
        $this->em->flush();

        return $venue;
    }

    /**
     * Teams get ids from team-ids.csv when they have one. The other new teams are numbered after the highest id
     * of the database and of the file, so no automatic id can take an id that is kept for a team created later.
     */
    private function writeTeams(ImportPlanDTO $plan): void
    {
        $pinned = [];
        foreach ($plan->teamIds as $name => $id) {
            $pinned[mb_strtolower($name)] = $id;
        }
        $nextId = null;
        if ($pinned !== []) {
            $maxId = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM classic_team');
            $nextId = max($maxId, ...array_values($pinned)) + 1;
            $planned = array_map(static fn($team): string => mb_strtolower($team->name), $plan->teams);
            foreach ($plan->teamIds as $name => $id) {
                if (!in_array(mb_strtolower($name), $planned, true)) {
                    $this->warnings[] = 'Team "' . $name . '" (id ' . $id . ') from team-ids.csv is not in this import.';
                }
            }
        }

        foreach ($plan->teams as $planned) {
            $town = $this->findTown($planned->townName)
                ?? throw new RuntimeException('Town not found: ' . $planned->townName);
            $pinnedId = $pinned[mb_strtolower($planned->name)] ?? null;
            $team = $this->em->getRepository(Team::class)->findOneBy(['name' => $planned->name, 'town' => $town]);
            if ($team !== null && $pinnedId !== null && $team->getId() !== $pinnedId) {
                $this->warnings[] = 'Team "' . $planned->name . '" already has id ' . $team->getId() . ', not ' . $pinnedId . '.';
            }
            if ($team === null && $nextId === null) {
                $team = new Team();
                $team->setName($planned->name);
                $team->setTown($town);
                $this->em->persist($team);
                $this->count($this->created, 'teams');
            } elseif ($team === null) {
                $id = $pinnedId ?? $nextId++;
                $holder = $this->em->find(Team::class, $id);
                if ($holder !== null) {
                    throw new RuntimeException('Id ' . $id . ' for the team "' . $planned->name . '" is taken by the team "' . $holder->getName() . '".');
                }
                $this->em->getConnection()->insert('classic_team', ['id' => $id, 'name' => $planned->name, 'town_id' => $town->getId()]);
                $team = $this->em->find(Team::class, $id) ?? throw new RuntimeException('Team ' . $id . ' was not created.');
                $this->count($this->created, 'teams');
            }
            $this->teams[$planned->name] = $team;
        }
        $this->em->flush();
    }

    private function writeTournament(
        ImportPlanDTO $plan,
        PlannedTournamentDTO $planned,
        Season $season,
        Venue $venue,
        Player $owner,
    ): void {
        $details = $planned->details;
        $seasonStart = $season->getStartedAt();
        $seasonEnd = $season->getEndedAt();
        if (($seasonStart !== null && $details->endedAt < $seasonStart) || ($seasonEnd !== null && $details->endedAt > $seasonEnd)) {
            throw new RuntimeException($details->name . ': the end date is outside the season ' . $season->getName() . '.');
        }
        // The claims are dated by the tournament, not by the day of the import.
        $claimCreatedAt = $details->startedAt;
        $claimResolvedAt = max($details->startedAt, $details->endedAt);

        $tournament = $this->em->getRepository(Tournament::class)->findOneBy([
            'name' => $details->name,
            'startedAt' => $details->startedAt,
        ]);
        $isNew = $tournament === null;
        if ($tournament === null) {
            $tournament = new Tournament();
            $this->em->persist($tournament);
            $this->count($this->created, 'tournaments');
        } else {
            $this->count($this->updated, 'tournaments');
        }
        $tournament->setName($details->name);
        $tournament->setStatus(TournamentStatus::Published);
        $tournament->setFormat($details->format);
        $tournament->setOnlineMode($details->onlineMode);
        $tournament->setCreatedBy($owner);
        $tournament->setSeason($season);
        $tournament->setStartedAt($details->startedAt);
        $tournament->setEndedAt($details->endedAt);
        $tournament->setToursCount(count($details->questionsPerTour));
        $tournament->setQuestionsPerTourMap($details->questionsPerTour);
        $tournament->setDifficulty($details->difficulty);
        $tournament->setTrueDl($details->trueDl);
        $tournament->setDiscussionLink($details->discussionLink);
        // The historical tournament is archived: no new sessions, results, squads or appeals, no editing.
        $tournament->setRegistrationDeadline($details->endedAt);
        $tournament->setSubmissionDeadline($details->endedAt);
        $tournament->setAppealDeadline($details->endedAt);
        $this->em->flush();

        $this->writeOfficials($tournament, $plan, $planned);

        $claim = $isNew ? null : $this->em->getRepository(TournamentModerationClaim::class)->findOneBy(['tournament' => $tournament]);
        if ($claim === null) {
            $claim = new TournamentModerationClaim();
            $claim->setTournament($tournament);
            $claim->setStatus(TournamentModerationStatus::Approved);
            $claim->setCreatedAt($claimCreatedAt);
            $claim->setResolvedAt($claimResolvedAt);
            $this->em->persist($claim);
            $this->count($this->created, 'moderation claims');
        }

        $session = $isNew ? null : $this->em->getRepository(TournamentSession::class)->findOneBy(['tournament' => $tournament, 'venue' => $venue]);
        $sessionIsNew = $session === null;
        if ($session === null) {
            $session = new TournamentSession();
            $session->setTournament($tournament);
            $session->setVenue($venue);
            $this->em->persist($session);
            $this->count($this->created, 'sessions');
        }
        $session->setRepresentative($owner);
        $session->setHost($this->players[$planned->hostKey]);
        $session->setPlayedAt($details->startedAt);
        $session->setEstimatedTeams(count($planned->teams));
        $session->setIsOnline(true);
        $this->em->flush();

        $sessionClaim = $sessionIsNew ? null : $this->em->getRepository(SessionClaim::class)->findOneBy(['session' => $session]);
        if ($sessionClaim === null) {
            $sessionClaim = new SessionClaim();
            $sessionClaim->setSession($session);
            $sessionClaim->setPlayer($owner);
            $sessionClaim->setStatus(SessionClaimStatus::Approved);
            $sessionClaim->setCreatedAt($claimCreatedAt);
            $sessionClaim->setResolvedAt($claimResolvedAt);
            $this->em->persist($sessionClaim);
            $this->count($this->created, 'session claims');
        }

        $host = $this->players[$planned->hostKey];
        if ($sessionIsNew || $this->em->getRepository(TournamentSessionHostHistory::class)->findOneBy(['session' => $session, 'player' => $host]) === null) {
            $history = new TournamentSessionHostHistory();
            $history->setSession($session);
            $history->setPlayer($host);
            $this->em->persist($history);
            $this->count($this->created, 'host history');
        }
        $this->em->flush();

        foreach ($planned->teams as $plannedTeam) {
            $this->writeSessionTeam($session, $plannedTeam, $details->removedQuestions, $sessionIsNew);
        }
        $this->em->flush();
    }

    private function writeOfficials(Tournament $tournament, ImportPlanDTO $plan, PlannedTournamentDTO $planned): void
    {
        $roles = [
            [TournamentOfficialRole::Organizer, $planned->organizerKeys],
            [TournamentOfficialRole::Editor, $planned->editorKeys],
            [TournamentOfficialRole::GameJury, $planned->gameJuryKeys],
            [TournamentOfficialRole::AppealJury, $planned->appealJuryKeys],
        ];
        foreach ($roles as [$role, $keys]) {
            foreach (array_unique($keys) as $key) {
                $player = $this->players[$key];
                if ($this->em->getRepository(TournamentOfficial::class)->findOneBy(['tournament' => $tournament, 'player' => $player, 'role' => $role]) !== null) {
                    continue;
                }
                $official = new TournamentOfficial();
                $official->setTournament($tournament);
                $official->setPlayer($player);
                $official->setRole($role);
                $this->em->persist($official);
                $this->count($this->created, 'tournament officials');
            }
        }
        $this->em->flush();
    }

    /**
     * @param list<int> $removedQuestions
     */
    private function writeSessionTeam(
        TournamentSession $session,
        PlannedSessionTeamDTO $planned,
        array $removedQuestions,
        bool $sessionIsNew,
    ): void {
        $team = $this->teams[$planned->teamName];
        $sessionTeam = $sessionIsNew ? null : $this->em->getRepository(TournamentSessionTeam::class)->findOneBy(['tournamentSession' => $session, 'team' => $team]);
        $isNew = $sessionTeam === null;
        if ($sessionTeam === null) {
            $sessionTeam = new TournamentSessionTeam();
            $sessionTeam->setTournamentSession($session);
            $sessionTeam->setTeam($team);
            $this->em->persist($sessionTeam);
            $this->count($this->created, 'session teams');
        }
        $sessionTeam->setScore($planned->score);
        $sessionTeam->setResultsSubmitted(true);
        if ($planned->oneTimeName !== null) {
            $sessionTeam->setOneTimeName($planned->oneTimeName);
        }

        $answers = [];
        if (!$isNew) {
            foreach ($this->em->getRepository(TournamentSessionTeamAnswer::class)->findBy(['tournamentSessionTeam' => $sessionTeam]) as $answer) {
                $answers[$answer->getQuestionNumber()] = $answer;
            }
        }
        $removed = array_flip([...$removedQuestions, ...$planned->removedQuestions]);
        foreach ($planned->answers as $question => $isCorrect) {
            $answer = $answers[$question] ?? null;
            if ($answer === null) {
                $answer = new TournamentSessionTeamAnswer();
                $answer->setTournamentSessionTeam($sessionTeam);
                $answer->setQuestionNumber($question);
                $this->em->persist($answer);
                $this->count($this->created, 'answers');
            }
            $answer->setIsCorrect($isCorrect);
            $answer->setIsQuestionRemoved(isset($removed[$question]));
        }

        $existingMembers = [];
        if (!$isNew) {
            foreach ($this->em->getRepository(TournamentSessionTeamPlayer::class)->findBy(['tournamentSessionTeam' => $sessionTeam]) as $member) {
                $existingMembers[$member->getPlayer()->getId()] = $member;
            }
        }
        foreach ($planned->members as $plannedMember) {
            $player = $this->players[$plannedMember->playerKey];
            $member = $existingMembers[$player->getId()] ?? null;
            if ($member === null) {
                $member = new TournamentSessionTeamPlayer();
                $member->setTournamentSessionTeam($sessionTeam);
                $member->setPlayer($player);
                $this->em->persist($member);
                $this->count($this->created, 'squad players');
            }
            $member->setIsCaptain($plannedMember->isCaptain);
            $member->setIsLegionary($plannedMember->isLegionary);
        }
    }

    private function writeTeamPlayers(ImportPlanDTO $plan, Season $season): void
    {
        foreach ($plan->teamPlayers as $planned) {
            $team = $this->teams[$planned->teamName]
                ?? $this->em->getRepository(Team::class)->findOneBy(['name' => $planned->teamName])
                ?? throw new RuntimeException('Team not found: ' . $planned->teamName);
            $player = $this->players[$planned->playerKey];
            $teamPlayer = $this->em->getRepository(TeamPlayer::class)->findOneBy(['player' => $player, 'season' => $season]);
            if ($teamPlayer !== null && $teamPlayer->getTeam() !== $team) {
                $this->warnings[] = $player->getLastName() . ' ' . $player->getFirstName() . ' is already in the squad of '
                    . $teamPlayer->getTeam()->getName() . ' for the season, not moved to ' . $team->getName() . '.';
                continue;
            }
            if ($teamPlayer === null) {
                $teamPlayer = new TeamPlayer();
                $teamPlayer->setTeam($team);
                $teamPlayer->setPlayer($player);
                $teamPlayer->setSeason($season);
                $this->em->persist($teamPlayer);
                $this->count($this->created, 'squad members');
            }
            $teamPlayer->setIsCaptain($planned->isCaptain);

            $joined = $this->em->getRepository(TeamPlayerTransfer::class)->findOneBy([
                'player' => $player,
                'team' => $team,
                'season' => $season,
                'type' => TeamPlayerTransferType::Joined,
            ]);
            if ($joined === null) {
                $transfer = new TeamPlayerTransfer();
                $transfer->setPlayer($player);
                $transfer->setTeam($team);
                $transfer->setSeason($season);
                $transfer->setType(TeamPlayerTransferType::Joined);
                $transfer->setDate($planned->joinedAt);
                $this->em->persist($transfer);
                $this->count($this->created, 'transfers');
            }
        }
        $this->em->flush();
    }

    /**
     * A player joins the squad of the team on the date of his first imported tournament for it (a member of the
     * squad who did not play: on the date of the first tournament of the team). Tournaments of one import can be
     * older than the ones imported before, so earlier dates are moved back. A date is never moved forward.
     */
    private function alignJoinDates(Season $season): void
    {
        $this->em->flush();
        $teamFirst = [];
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(st.team) AS teamId', 'MIN(tr.startedAt) AS firstStart')
            ->from(TournamentSessionTeam::class, 'st')
            ->join('st.tournamentSession', 'ses')
            ->join('ses.tournament', 'tr')
            ->where('tr.season = :season')
            ->groupBy('st.team')
            ->setParameter('season', $season)
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $teamFirst[(int) $row['teamId']] = new DateTimeImmutable((string) $row['firstStart']);
        }

        $playerTeamFirst = [];
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(stp.player) AS playerId', 'IDENTITY(st.team) AS teamId', 'MIN(tr.startedAt) AS firstStart')
            ->from(TournamentSessionTeamPlayer::class, 'stp')
            ->join('stp.tournamentSessionTeam', 'st')
            ->join('st.tournamentSession', 'ses')
            ->join('ses.tournament', 'tr')
            ->where('tr.season = :season')
            ->groupBy('stp.player', 'st.team')
            ->setParameter('season', $season)
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $playerTeamFirst[(int) $row['playerId']][(int) $row['teamId']] = new DateTimeImmutable((string) $row['firstStart']);
        }

        $transfers = $this->em->getRepository(TeamPlayerTransfer::class)->findBy([
            'season' => $season,
            'type' => TeamPlayerTransferType::Joined,
        ]);
        foreach ($transfers as $transfer) {
            $teamId = (int) $transfer->getTeam()->getId();
            $desired = $playerTeamFirst[(int) $transfer->getPlayer()->getId()][$teamId] ?? $teamFirst[$teamId] ?? null;
            if ($desired !== null && $desired->format('Y-m-d') < $transfer->getDate()->format('Y-m-d')) {
                $transfer->setDate(new DateTimeImmutable($desired->format('Y-m-d')));
                $this->count($this->updated, 'transfers');
            }
        }
        $this->em->flush();
    }

    private function findTown(?string $name): ?Town
    {
        if ($name === null) {
            return null;
        }
        $towns = $this->em->getRepository(Town::class);

        return $towns->findOneBy(['name' => $name])
            ?? $towns->findOneBy(['name' => NameNormalizer::normalizeApostrophes($name)]);
    }

    /**
     * @param array<string, int> $counter
     */
    private function count(array &$counter, string $kind): void
    {
        $counter[$kind] = ($counter[$kind] ?? 0) + 1;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function invalidateCache(ImportPlanDTO $plan): void
    {
        $tags = [CacheTag::TournamentList->value, CacheTag::Venues->value];
        foreach ($this->players as $player) {
            $tags[] = CacheTag::player((int) $player->getId());
            $tags[] = CacheTag::playerSquad((int) $player->getId());
        }
        foreach ($this->teams as $team) {
            $tags[] = CacheTag::team((int) $team->getId());
        }
        $tournamentIds = $this->em->getRepository(Tournament::class)->findBy(['name' => array_map(
            static fn(PlannedTournamentDTO $tournament): string => $tournament->details->name,
            $plan->tournaments,
        )]);
        foreach ($tournamentIds as $tournament) {
            $tags[] = CacheTag::tournament((int) $tournament->getId());
            $tags[] = CacheTag::menuTournament((int) $tournament->getId());
        }
        $this->cache->invalidateTags($tags);
    }
}
