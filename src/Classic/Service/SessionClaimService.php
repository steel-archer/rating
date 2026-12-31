<?php

declare(strict_types=1);

namespace App\Classic\Service;

use App\Classic\DTO\Request\Session\AddDateRequestDTO;
use App\Classic\DTO\Request\Session\ClaimRequestDTO;
use App\Classic\DTO\Request\Session\RejectRequestDTO;
use App\Classic\DTO\Request\Session\UpdateRequestDTO;
use App\Classic\DTO\Response\My\OrganizerSessionClaimsDTO;
use App\Classic\DTO\Response\My\SessionClaimGroupDTO;
use App\Classic\DTO\Response\Tournament\SessionClaimDTO;
use App\Common\Entity\Player;
use App\Classic\Entity\SessionClaim;
use App\Classic\Enum\SessionClaimStatus;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionHostHistory;
use App\Classic\Enum\TournamentOnlineMode;
use App\Common\Mapping\Mapper;
use App\Common\Repository\PlayerRepository;
use App\Classic\Repository\AppealRepository;
use App\Classic\Repository\SessionClaimRepository;
use App\Classic\Repository\TournamentOfficialRepository;
use App\Classic\Repository\TournamentSessionHostHistoryRepository;
use App\Classic\Repository\TournamentSessionRepository;
use App\Classic\Repository\TournamentSessionTeamAnswerRepository;
use App\Classic\Repository\TournamentSessionTeamPlayerRepository;
use App\Classic\Repository\TournamentSessionTeamRepository;
use App\Common\Repository\VenueRepresentativeRepository;
use App\Common\Repository\VenueRepository;
use App\Classic\Service\Cache\CacheInvalidator;
use App\Common\Service\UserContactsService;
use DateMalformedStringException;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use LogicException;
use Psr\Cache\InvalidArgumentException;

class SessionClaimService
{
    public function __construct(
        private EntityManagerInterface $em,
        private SessionClaimRepository $claimRepository,
        private VenueRepository $venueRepository,
        private PlayerRepository $playerRepository,
        private TournamentSessionTeamRepository $sessionTeamRepository,
        private TournamentSessionRepository $sessionRepository,
        private TournamentSessionTeamAnswerRepository $answerRepository,
        private TournamentSessionTeamPlayerRepository $sessionTeamPlayerRepository,
        private AppealRepository $appealRepository,
        private VenueRepresentativeRepository $representativeRepository,
        private TournamentOfficialRepository $officialRepository,
        private TournamentSessionHostHistoryRepository $hostHistoryRepository,
        private CacheInvalidator $cacheInvalidator,
        private UserContactsService $contactsService,
        private Mapper $mapper,
    ) {
    }

    /**
     * Load all claims for the organizer in one query and split them into
     * pending / approved (active tournaments only) / rejected groups in memory.
     */
    public function getClaimGroupsByOrganizer(Player $player): OrganizerSessionClaimsDTO
    {
        $claims = $this->claimRepository->findByOrganizer($player);
        $now = new DateTimeImmutable();

        $pending = [];
        $approved = [];
        $rejected = [];
        foreach ($claims as $claim) {
            switch ($claim->getStatus()) {
                case SessionClaimStatus::Pending:
                    $pending[] = $claim;
                    break;
                case SessionClaimStatus::Approved:
                    if ($this->isActiveTournament($claim, $now)) {
                        $approved[] = $claim;
                    }
                    break;
                case SessionClaimStatus::Rejected:
                    $rejected[] = $claim;
                    break;
            }
        }

        return new OrganizerSessionClaimsDTO(
            pending: $this->buildClaimGroups($pending),
            approved: $this->buildClaimGroups($approved),
            rejected: $this->buildClaimGroups($rejected),
        );
    }

    private function isActiveTournament(SessionClaim $claim, DateTimeImmutable $now): bool
    {
        $endedAt = $claim->getSession()->getTournament()->getEndedAt();

        return $endedAt === null || $endedAt > $now;
    }

    /**
     * @param list<SessionClaim> $claims
     * @return list<SessionClaimGroupDTO>
     */
    private function buildClaimGroups(array $claims): array
    {
        $grouped = [];
        $venueIds = [];
        foreach ($claims as $claim) {
            $tournament = $claim->getSession()->getTournament();
            $tournamentId = $tournament->getId();
            if (!isset($grouped[$tournamentId])) {
                $grouped[$tournamentId] = [
                    'tournament' => $tournament,
                    'claims' => [],
                ];
            }
            $grouped[$tournamentId]['claims'][] = $claim;
            $venueIds[] = $claim->getSession()->getVenue()->getId();
        }

        $venueSessionCounts = $venueIds
                |> array_unique(...)
                |> array_values(...)
                |> $this->sessionRepository->countPlayedByVenueIds(...);

        return array_values(array_map(
            function (array $group) use ($venueSessionCounts) {
                /** @var list<SessionClaimDTO> $claims */
                $claims = array_map(
                    fn(SessionClaim $claim) => $this->mapper->map(
                        $claim,
                        SessionClaimDTO::class,
                        [
                            'playerContacts' => $this->contactsService->getContacts($claim->getPlayer()->getUser()),
                            'venueSessionCounts' => $venueSessionCounts,
                        ],
                    ),
                    $group['claims'],
                );

                return new SessionClaimGroupDTO(
                    tournamentId: $group['tournament']->getId(),
                    tournamentName: $group['tournament']->getName(),
                    claims: $claims,
                );
            },
            $grouped,
        ));
    }

    /**
     * @throws DateMalformedStringException
     * @throws InvalidArgumentException
     * @throws LogicException
     * @throws NonUniqueResultException
     */
    public function submit(Tournament $tournament, Player $player, ClaimRequestDTO $dto): void
    {
        if (!$tournament->isRegistrationOpen()) {
            throw new LogicException('session_claim.error.registration_closed');
        }

        $venue = $this->venueRepository->find($dto->venueId)
            ?? throw new LogicException('common.not_found');

        if (!$this->representativeRepository->isRepresentative($player, $venue)) {
            throw new LogicException('session_claim.error.not_representative');
        }

        $onlineMode = $tournament->getOnlineMode();
        if ($onlineMode === TournamentOnlineMode::Offline && $venue->isOnline()) {
            throw new LogicException('session_claim.error.online_venue_offline_tournament');
        }

        $playedAt = $dto->playedAt !== null ? new DateTimeImmutable($dto->playedAt) : null;
        $this->validateDate($tournament, $playedAt);

        $host = $this->resolveHost($dto->hostId);

        $session = new TournamentSession();
        $session->setTournament($tournament);
        $session->setVenue($venue);
        $session->setRepresentative($player);
        $session->setPlayedAt($playedAt);
        $session->setEstimatedTeams($dto->estimatedTeams);
        $session->setAnnouncementUrl($dto->announcementUrl);
        $session->setHost($host);

        $isOnline = match ($onlineMode) {
            TournamentOnlineMode::Online => true,
            TournamentOnlineMode::Offline => false,
            TournamentOnlineMode::Mixed => $venue->isOnline() || $dto->isOnline,
        };
        $session->setIsOnline($isOnline);

        $claim = new SessionClaim();
        $claim->setSession($session);
        $claim->setPlayer($player);

        $this->em->persist($session);
        $this->em->persist($claim);
        $this->em->flush();

        $this->cacheInvalidator->invalidateTournament($tournament);
    }

    /**
     * @throws DateMalformedStringException
     * @throws LogicException
     * @throws NonUniqueResultException
     */
    public function update(TournamentSession $session, Player $player, UpdateRequestDTO $dto): void
    {
        $this->ensureSessionOwner($player, $session);

        if (!$session->getTournament()->isRegistrationOpen()) {
            throw new LogicException('session_claim.error.registration_closed');
        }

        $playedAt = $dto->playedAt !== null ? new DateTimeImmutable($dto->playedAt) : null;
        $this->validateDate($session->getTournament(), $playedAt);

        $session->setPlayedAt($playedAt);
        $session->setEstimatedTeams($dto->estimatedTeams);
        $session->setAnnouncementUrl($dto->announcementUrl);

        $newHost = $this->resolveHost($dto->hostId);
        $session->setHost($newHost);

        /*
         * If the claim is already approved, the newly assigned host gains access
         * to the package right away, so record them in the host history too. A
         * still-pending claim grants no access yet, hence nothing is recorded.
         */
        $claim = $this->claimRepository->findBySession($session);
        if ($claim !== null && $claim->getStatus() === SessionClaimStatus::Approved) {
            $this->recordHost($session, $newHost);
        }

        $this->em->flush();
    }

    /**
     * Adds the missing play date to an approved claim. Without a date no results
     * can be entered, and update() works only until the registration closes, so
     * the date alone, and only once, can be added while results are accepted.
     *
     * @throws DateMalformedStringException
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function addDate(TournamentSession $session, Player $player, AddDateRequestDTO $dto): void
    {
        $this->ensureSessionOwner($player, $session);

        $claim = $this->claimRepository->findBySession($session)
            ?? throw new LogicException('session_claim.error.no_claim');

        if ($claim->getStatus() !== SessionClaimStatus::Approved) {
            throw new LogicException('session_claim.error.not_approved');
        }

        $tournament = $session->getTournament();
        if (!$tournament->isSubmissionOpen()) {
            throw new LogicException('session_claim.results_closed');
        }

        if ($session->getPlayedAt() !== null) {
            throw new LogicException('session_claim.error.date_already_set');
        }

        if ($dto->playedAt === null) {
            throw new LogicException('session_claim.error.date_required');
        }

        $playedAt = new DateTimeImmutable($dto->playedAt);
        $this->validateDate($tournament, $playedAt);

        $session->setPlayedAt($playedAt);

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament($tournament);
    }

    /**
     * @throws LogicException
     * @throws NonUniqueResultException
     */
    private function resolveHost(?int $hostId): Player
    {
        if ($hostId === null) {
            throw new LogicException('session_claim.error.host_required');
        }

        // findWithTown eager-loads the user relation, so hasUser() is reliable
        // (the inverse OneToOne side is not lazy-loaded via find()).
        $host = $this->playerRepository->findWithTown($hostId)
            ?? throw new LogicException('session_claim.error.host_not_found');

        if (!$host->hasUser()) {
            throw new LogicException('session_claim.error.host_no_account');
        }

        return $host;
    }

    /**
     * @throws LogicException
     * @throws InvalidArgumentException
     */
    public function approve(TournamentSession $session, Player $player): void
    {
        $this->ensureOrganizer($player, $session->getTournament());

        $claim = $this->claimRepository->findBySession($session)
            ?? throw new LogicException('session_claim.error.no_claim');

        // Organizers may approve a pending claim or reverse a previous rejection
        // (the feedback: a rejected claim must not disappear and stay unfixable).
        if (!in_array($claim->getStatus(), [SessionClaimStatus::Pending, SessionClaimStatus::Rejected], true)) {
            throw new LogicException('session_claim.error.not_pending');
        }

        $claim->setStatus(SessionClaimStatus::Approved);
        $claim->setComment(null);
        $claim->setResolvedAt(new DateTimeImmutable());

        /*
         * From this moment the host can download the question package, so record
         * them in the host history (shown in the list of sessions).
         */
        $this->recordHost($session, $session->getHost());

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament($session->getTournament());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function reject(TournamentSession $session, Player $player, RejectRequestDTO $dto): void
    {
        $this->ensureOrganizer($player, $session->getTournament());

        $claim = $this->claimRepository->findBySession($session)
            ?? throw new LogicException('session_claim.error.no_claim');

        if ($claim->getStatus() !== SessionClaimStatus::Pending) {
            throw new LogicException('session_claim.error.not_pending');
        }

        $claim->setStatus(SessionClaimStatus::Rejected);
        $claim->setComment($dto->comment);
        $claim->setResolvedAt(new DateTimeImmutable());

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament($session->getTournament());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function revoke(TournamentSession $session, Player $player): void
    {
        $this->ensureOrganizer($player, $session->getTournament());

        $claim = $this->claimRepository->findBySession($session)
            ?? throw new LogicException('session_claim.error.no_claim');

        if ($claim->getStatus() !== SessionClaimStatus::Approved) {
            throw new LogicException('session_claim.error.not_approved');
        }

        $this->deleteSessionData($session);

        $claim->setStatus(SessionClaimStatus::Revoked);
        $claim->setResolvedAt(new DateTimeImmutable());

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournamentWithParticipants($session->getTournament());
    }

    private function deleteSessionData(TournamentSession $session): void
    {
        $sessionTeamIds = $this->sessionTeamRepository->findIdsBySession($session);

        if ($sessionTeamIds === []) {
            return;
        }

        $answerIds = $this->answerRepository->findIdsBySessionTeamIds($sessionTeamIds);
        $this->appealRepository->deleteByAnswerIds($answerIds);
        $this->answerRepository->deleteBySessionTeamIds($sessionTeamIds);
        $this->sessionTeamPlayerRepository->deleteBySessionTeamIds($sessionTeamIds);
        $this->sessionTeamRepository->deleteByIds($sessionTeamIds);
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function resubmit(TournamentSession $session, Player $player): void
    {
        $this->ensureSessionOwner($player, $session);

        if (!$session->getTournament()->isRegistrationOpen()) {
            throw new LogicException('session_claim.error.registration_closed');
        }

        $this->validateDate($session->getTournament(), $session->getPlayedAt());

        $claim = $this->claimRepository->findBySession($session)
            ?? throw new LogicException('session_claim.error.no_claim');

        if ($claim->getStatus() !== SessionClaimStatus::Rejected) {
            throw new LogicException('session_claim.error.not_rejected');
        }

        $claim->setStatus(SessionClaimStatus::Pending);
        $claim->setComment(null);
        $claim->setCreatedAt(new DateTimeImmutable());
        $claim->setResolvedAt(null);

        $this->em->flush();

        $this->cacheInvalidator->invalidateTournament($session->getTournament());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function delete(TournamentSession $session, Player $player): void
    {
        $this->ensureSessionOwner($player, $session);

        $teamCounts = $this->sessionTeamRepository->countBySessionIds([$session->getId()]);
        if (($teamCounts[$session->getId()] ?? 0) > 0) {
            throw new LogicException('session_claim.error.has_results');
        }

        $claim = $this->claimRepository->findBySession($session);
        $tournament = $session->getTournament();

        // An approved claim can only be revoked by the organizer.
        if ($claim?->getStatus() === SessionClaimStatus::Approved) {
            throw new LogicException('session_claim.error.delete_approved');
        }

        if (!$tournament->isRegistrationOpen()) {
            throw new LogicException('session_claim.error.registration_closed');
        }

        if ($claim !== null) {
            $this->em->remove($claim);
        }

        // Remove host-history rows first to satisfy the foreign key constraint.
        $this->hostHistoryRepository->deleteBySession($session);

        $this->em->remove($session);
        $this->em->flush();

        $this->cacheInvalidator->invalidateTournament($tournament);
    }

    /**
     * Records a host in the session host history unless already present (the
     * unique (session, player) constraint means a player is listed once even
     * if reassigned as host after being removed).
     */
    private function recordHost(TournamentSession $session, Player $host): void
    {
        if ($this->hostHistoryRepository->existsForSessionAndPlayer($session, $host)) {
            return;
        }

        $entry = new TournamentSessionHostHistory();
        $entry->setSession($session);
        $entry->setPlayer($host);

        $this->em->persist($entry);
    }

    /**
     * @throws LogicException
     */
    private function ensureOrganizer(Player $player, Tournament $tournament): void
    {
        if (!$this->officialRepository->isOrganizer($player, $tournament)) {
            throw new LogicException('common.error');
        }
    }

    /**
     * @throws LogicException
     */
    private function ensureSessionOwner(Player $player, TournamentSession $session): void
    {
        // A claim is shared across every representative of the session's venue.
        if (!$this->representativeRepository->isRepresentative($player, $session->getVenue())) {
            throw new LogicException('common.error');
        }
    }

    /**
     * @throws LogicException
     */
    private function validateDate(Tournament $tournament, ?DateTimeImmutable $playedAt): void
    {
        if ($playedAt === null) {
            return;
        }

        if ($tournament->getStartedAt() !== null && $playedAt < $tournament->getStartedAt()) {
            throw new LogicException('session_claim.error.date_before_start');
        }

        if ($tournament->getEndedAt() !== null && $playedAt > $tournament->getEndedAt()) {
            throw new LogicException('session_claim.error.date_after_end');
        }
    }
}
