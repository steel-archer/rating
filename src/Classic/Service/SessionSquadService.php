<?php

declare(strict_types=1);

namespace App\Classic\Service;

use App\Classic\DTO\Request\Session\SquadPlayerDTO;
use App\Classic\DTO\Request\Session\SquadRequestDTO;
use App\Classic\DTO\Response\Tournament\SessionTeamPlayerSuggestDTO;
use App\Common\Entity\Player;
use App\Classic\Entity\Team;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamPlayer;
use App\Classic\Enum\SessionClaimStatus;
use App\Common\Mapping\Mapper;
use App\Common\Repository\PlayerRepository;
use App\Common\Service\PlayerFactory;
use App\Classic\Repository\AppealRepository;
use App\Classic\Repository\SessionClaimRepository;
use App\Classic\Repository\TeamPlayerRepository;
use App\Classic\Repository\TeamPlayerTransferRepository;
use App\Classic\Repository\TeamRepository;
use App\Classic\Repository\TournamentDocumentDownloadRepository;
use App\Classic\Repository\TournamentSessionHostHistoryRepository;
use App\Classic\Repository\TournamentSessionTeamAnswerRepository;
use App\Classic\Repository\TournamentSessionTeamRepository;
use App\Classic\Repository\TournamentSessionTeamPlayerRepository;
use App\Classic\Service\Cache\CacheInvalidator;
use App\Common\Repository\TownRepository;
use App\Common\Repository\VenueRepresentativeRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SessionSquadService
{
    public function __construct(
        private EntityManagerInterface $em,
        private TeamRepository $teamRepository,
        private TownRepository $townRepository,
        private PlayerFactory $playerFactory,
        private PlayerRepository $playerRepository,
        private TeamPlayerRepository $teamPlayerRepository,
        private TeamPlayerTransferRepository $transferRepository,
        private TournamentSessionTeamRepository $sessionTeamRepository,
        private TournamentSessionTeamPlayerRepository $sessionTeamPlayerRepository,
        private TournamentSessionTeamAnswerRepository $sessionTeamAnswerRepository,
        private AppealRepository $appealRepository,
        private SessionClaimRepository $claimRepository,
        private TournamentSessionHostHistoryRepository $hostHistoryRepository,
        private TournamentDocumentDownloadRepository $documentDownloadRepository,
        private VenueRepresentativeRepository $representativeRepository,
        private CacheInvalidator $cacheInvalidator,
        private Mapper $mapper,
    ) {
    }

    /**
     * @return list<SessionTeamPlayerSuggestDTO>
     */
    public function getTeamPlayerSuggestions(TournamentSession $session, Team $team): array
    {
        $season = $session->getTournament()->getSeason();
        if ($season === null) {
            return [];
        }

        $baseSquadPlayerIds = [];
        $result = [];

        $squadMap = $this->teamPlayerRepository->getSquadMapBySeason($season);
        $squadInfo = $squadMap[$team->getId()] ?? null;

        if ($squadInfo !== null) {
            $baseSquadPlayerIds = $squadInfo['playerIds'];
            $captainId = $squadInfo['captainId'];
            $baseSquadPlayers = $this->teamPlayerRepository->findPlayersForTeamAndSeason($team, $season);

            foreach ($baseSquadPlayers as $player) {
                $result[] = $this->mapper->map($player, SessionTeamPlayerSuggestDTO::class, [
                    'group' => 'base',
                    'isCaptain' => $player->getId() === $captainId,
                ]);
            }
        }

        $seasonPlayers = $this->sessionTeamPlayerRepository->findPlayersByTeamAndSeason($team, $season);
        foreach ($seasonPlayers as $player) {
            if (!in_array($player->getId(), $baseSquadPlayerIds, true)) {
                $result[] = $this->mapper->map($player, SessionTeamPlayerSuggestDTO::class, [
                    'group' => 'season',
                ]);
            }
        }

        return $result;
    }

    /**
     * @throws AccessDeniedHttpException
     */
    public function ensureCanManageSquad(TournamentSession $session, Player $player): void
    {
        // A session is shared across every representative of its venue.
        if (!$this->representativeRepository->isRepresentative($player, $session->getVenue())) {
            throw new AccessDeniedHttpException();
        }

        $claim = $this->claimRepository->findBySession($session);
        if (
            $claim === null
            || $claim->getStatus() !== SessionClaimStatus::Approved
            || $session->getPlayedAt() === null
            || !$session->getTournament()->isSubmissionOpen()
            || $session->getPlayedAt() > new DateTimeImmutable('today')
        ) {
            throw new AccessDeniedHttpException();
        }
    }

    /**
     * @throws AccessDeniedHttpException
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function saveSquad(TournamentSession $session, Player $representative, SquadRequestDTO $dto): void
    {
        $this->ensureCanManageSquad($session, $representative);

        $team = $this->resolveTeam($dto);
        $this->validateNoDuplicate($session, $team);

        $players = $this->resolveAndValidatePlayers($session, $dto, []);
        $captainIndex = $this->resolveCaptainIndex($dto, $players);

        $sessionTeam = new TournamentSessionTeam();
        $sessionTeam->setTournamentSession($session);
        $sessionTeam->setTeam($team);
        $sessionTeam->setOneTimeName($dto->oneTimeName !== null ? trim($dto->oneTimeName) : null);

        $this->em->persist($sessionTeam);

        $baseSquadPlayerIds = $this->getBaseSquadPlayerIds($session, $team);

        foreach ($players as $index => $player) {
            $sessionTeamPlayer = new TournamentSessionTeamPlayer();
            $sessionTeamPlayer->setTournamentSessionTeam($sessionTeam);
            $sessionTeamPlayer->setPlayer($player);
            $sessionTeamPlayer->setIsCaptain($index === $captainIndex);
            $sessionTeamPlayer->setIsLegionary(!in_array($player->getId(), $baseSquadPlayerIds, true));

            $this->em->persist($sessionTeamPlayer);
        }

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournamentWithParticipants($session->getTournament());
    }

    /**
     * @throws LogicException
     */
    private function resolveTeam(SquadRequestDTO $dto): Team
    {
        if ($dto->teamId !== null) {
            return $this->teamRepository->find($dto->teamId)
                ?? throw new LogicException('common.not_found');
        }

        if ($dto->teamName === null || trim($dto->teamName) === '') {
            throw new LogicException('squad.error.team_required');
        }

        if ($dto->townId === null) {
            throw new LogicException('squad.error.town_required');
        }

        $town = $this->townRepository->find($dto->townId)
            ?? throw new LogicException('common.not_found');

        $team = new Team();
        $team->setName(trim($dto->teamName));
        $team->setTown($town);

        $this->em->persist($team);

        return $team;
    }

    /**
     * @throws LogicException
     */
    private function validateNoDuplicate(TournamentSession $session, Team $team): void
    {
        if ($team->getId() === null) {
            return;
        }

        $tournament = $session->getTournament();
        $teamIds = $this->sessionTeamRepository->findTeamIdsByTournament($tournament);

        if (in_array($team->getId(), $teamIds, true)) {
            throw new LogicException('squad.error.team_already_added');
        }
    }

    /**
     * @return list<int>
     */
    private function getBaseSquadPlayerIds(TournamentSession $session, Team $team): array
    {
        $season = $session->getTournament()->getSeason();
        if ($season === null || $team->getId() === null) {
            return [];
        }

        $playedAt = $session->getPlayedAt();
        if ($playedAt === null) {
            return [];
        }

        return $this->transferRepository->findPlayerIdsInTeamOnDate($team, $season, $playedAt);
    }

    /**
     * @return list<Player>
     * @throws LogicException
     */
    private function resolvePlayersForUpdate(
        TournamentSession $session,
        TournamentSessionTeam $sessionTeam,
        SquadRequestDTO $dto,
    ): array {
        $currentPlayers = $this->sessionTeamPlayerRepository->findBySessionTeamIds([$sessionTeam->getId()]);
        $excludePlayerIds = array_map(
            static fn(TournamentSessionTeamPlayer $stp) => $stp->getPlayer()->getId(),
            $currentPlayers,
        );

        return $this->resolveAndValidatePlayers($session, $dto, $excludePlayerIds);
    }

    /**
     * @param TournamentSession $session
     * @param SquadRequestDTO $dto
     * @param list<int|null> $excludePlayerIds Player IDs to exclude from "already played" check
     * @return list<Player>
     * @throws LogicException
     */
    private function resolveAndValidatePlayers(
        TournamentSession $session,
        SquadRequestDTO $dto,
        array $excludePlayerIds,
    ): array {
        if ($dto->players === []) {
            throw new LogicException('squad.error.min_players');
        }

        if (count($dto->players) > TeamManagementService::MAX_PLAYERS) {
            throw new LogicException('squad.error.max_players');
        }

        $tournament = $session->getTournament();
        $usedPlayerIds = $this->sessionTeamPlayerRepository->findPlayerIdsByTournament($tournament);
        $usedPlayerIds = array_diff($usedPlayerIds, $excludePlayerIds);

        // Batch-load existing players
        $existingIds = array_filter(array_map(
            static fn(SquadPlayerDTO $playerDto) => $playerDto->id,
            $dto->players,
        ));
        $existingPlayers = $existingIds !== []
            ? $this->playerRepository->findBy(['id' => $existingIds])
            : [];
        $existingPlayersById = [];
        foreach ($existingPlayers as $player) {
            $existingPlayersById[$player->getId()] = $player;
        }

        /*
         * Players who downloaded the package of this tournament must not be entered
         * as squad players (they could have seen the questions in advance). Only
         * hosts of approved sessions can download it, so the download log alone
         * decides. The host history only names the venues in the message: it is
         * deleted together with the claim, while the log stays.
         */
        $downloadedPlayerIds = $this->documentDownloadRepository->findPlayerIdsWhoDownloadedForTournament(
            $tournament,
            array_values($existingIds),
        );
        $hostedVenues = $this->hostHistoryRepository->findHostedVenueNamesByTournament(
            $tournament,
            $downloadedPlayerIds,
        );

        $players = [];
        $seenIds = [];

        foreach ($dto->players as $playerDto) {
            $player = $this->resolvePlayer($playerDto, $existingPlayersById);
            $playerId = $player->getId();

            if ($playerId !== null) {
                if (in_array($playerId, $seenIds, true)) {
                    throw new LogicException('squad.error.duplicate_players');
                }

                if (in_array($playerId, $usedPlayerIds, true)) {
                    throw new LogicException(
                        'squad.error.player_already_played:' . $player->getFullName(),
                    );
                }

                if (in_array($playerId, $downloadedPlayerIds, true)) {
                    throw new LogicException(
                        isset($hostedVenues[$playerId])
                            ? 'squad.error.player_was_host_downloaded:'
                                . $player->getFullName()
                                . "\x1F"
                                . implode(', ', $hostedVenues[$playerId])
                            : 'squad.error.player_downloaded_package:' . $player->getFullName(),
                    );
                }

                $seenIds[] = $playerId;
            }

            $players[] = $player;
        }

        return $players;
    }

    /**
     * @param array<int, Player> $preloadedPlayers
     * @throws LogicException
     */
    private function resolvePlayer(SquadPlayerDTO $dto, array $preloadedPlayers = []): Player
    {
        if ($dto->id !== null) {
            return $preloadedPlayers[$dto->id]
                ?? throw new LogicException('common.not_found');
        }

        // Keep squad-specific wording for the required name fields; the shared
        // factory validates the rest (town/country resolution).
        if ($dto->lastName === null || trim($dto->lastName) === '') {
            throw new LogicException('squad.error.player_last_name_required');
        }

        if ($dto->firstName === null || trim($dto->firstName) === '') {
            throw new LogicException('squad.error.player_first_name_required');
        }

        try {
            return $this->playerFactory->create(
                lastName: $dto->lastName,
                firstName: $dto->firstName,
                patronymic: $dto->patronymic,
                townId: $dto->townId,
                townName: $dto->townName,
                countryId: $dto->countryId,
            );
        } catch (LogicException $ex) {
            // Re-map the factory's generic "country required" to the squad wording.
            if ($ex->getMessage() === 'player.error.country_required') {
                throw new LogicException('squad.error.country_required');
            }

            throw $ex;
        }
    }

    /**
     * Resolves the captain index. The captain is optional: when none is chosen
     * (or the index points past the squad) the squad is saved without a captain.
     *
     * @param SquadRequestDTO $dto
     * @param list<Player> $players
     * @return int|null
     */
    private function resolveCaptainIndex(SquadRequestDTO $dto, array $players): ?int
    {
        if ($dto->captainIndex === null || $dto->captainIndex >= count($players)) {
            return null;
        }

        return $dto->captainIndex;
    }

    /**
     * @throws AccessDeniedHttpException
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function updateSquad(TournamentSessionTeam $sessionTeam, Player $representative, SquadRequestDTO $dto): void
    {
        $session = $sessionTeam->getTournamentSession();
        $this->ensureCanManageSquad($session, $representative);

        $players = $this->resolvePlayersForUpdate($session, $sessionTeam, $dto);
        $captainIndex = $this->resolveCaptainIndex($dto, $players);

        $sessionTeam->setOneTimeName($dto->oneTimeName !== null ? trim($dto->oneTimeName) : null);

        $existingEntries = $this->sessionTeamPlayerRepository->findBySessionTeamIds([$sessionTeam->getId()]);
        $existingByPlayerId = [];
        foreach ($existingEntries as $entry) {
            $existingByPlayerId[$entry->getPlayer()->getId()] = $entry;
        }

        $baseSquadPlayerIds = $this->getBaseSquadPlayerIds($session, $sessionTeam->getTeam());

        $newPlayerIds = [];
        foreach ($players as $index => $player) {
            $playerId = $player->getId();
            $newPlayerIds[] = $playerId;
            $isCaptain = $index === $captainIndex;
            $isLegionary = !in_array($playerId, $baseSquadPlayerIds, true);

            if ($playerId !== null && isset($existingByPlayerId[$playerId])) {
                $entry = $existingByPlayerId[$playerId];
                $entry->setIsCaptain($isCaptain);
                $entry->setIsLegionary($isLegionary);
            } else {
                $sessionTeamPlayer = new TournamentSessionTeamPlayer();
                $sessionTeamPlayer->setTournamentSessionTeam($sessionTeam);
                $sessionTeamPlayer->setPlayer($player);
                $sessionTeamPlayer->setIsCaptain($isCaptain);
                $sessionTeamPlayer->setIsLegionary($isLegionary);
                $this->em->persist($sessionTeamPlayer);
            }
        }

        foreach ($existingByPlayerId as $playerId => $entry) {
            if (!in_array($playerId, $newPlayerIds, true)) {
                $this->em->remove($entry);
            }
        }

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournamentWithParticipants($session->getTournament());
    }

    /**
     * @throws AccessDeniedHttpException
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function deleteSquad(TournamentSessionTeam $sessionTeam, Player $representative): void
    {
        $session = $sessionTeam->getTournamentSession();
        $this->ensureCanManageSquad($session, $representative);

        if ($this->appealRepository->findBySessionTeamIds([$sessionTeam->getId()]) !== []) {
            throw new LogicException('squad.error.has_appeal');
        }

        $this->sessionTeamAnswerRepository->deleteBySessionTeamIds([$sessionTeam->getId()]);

        $existingPlayers = $this->sessionTeamPlayerRepository->findBySessionTeamIds([$sessionTeam->getId()]);
        foreach ($existingPlayers as $existing) {
            $this->em->remove($existing);
        }

        $this->em->remove($sessionTeam);
        $this->em->flush();
        $this->cacheInvalidator->invalidateTournamentWithParticipants($session->getTournament());
    }
}
