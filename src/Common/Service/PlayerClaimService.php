<?php

declare(strict_types=1);

namespace App\Common\Service;

use App\Common\DTO\Request\ClaimExistingRequestDTO;
use App\Common\DTO\Request\ClaimNewRequestDTO;
use App\Common\DTO\Request\PlayerClaimApproveRequestDTO;
use App\Common\Entity\Country;
use App\Common\Entity\Player;
use App\Common\Entity\PlayerClaim;
use App\Common\Entity\Town;
use App\Common\Enum\PlayerClaimStatus;
use App\Common\Exception\PlayerClaimException;
use App\Common\Repository\CountryRepository;
use App\Common\Repository\PlayerClaimRepository;
use App\Common\Repository\PlayerRepository;
use App\Common\Repository\TownRepository;
use App\Common\Repository\UserRepository;
use App\Common\Entity\User;
use App\Common\Enum\CacheTag;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\InvalidArgumentException;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

class PlayerClaimService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $userRepository,
        private PlayerRepository $playerRepository,
        private PlayerClaimRepository $claimRepository,
        private TownRepository $townRepository,
        private CountryRepository $countryRepository,
        private TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function approve(int $id, PlayerClaimApproveRequestDTO $dto = new PlayerClaimApproveRequestDTO()): void
    {
        $claim = $this->findPendingClaim($id);

        if ($claim->getUser()->getPlayer() !== null) {
            throw new PlayerClaimException('User already has a player.');
        }

        if ($dto->playerId !== null && !$claim->isNew()) {
            throw new PlayerClaimException('common.error');
        }

        $isNewPlayerClaim = $claim->isNew();
        $townCreated = false;

        if ($isNewPlayerClaim) {
            $this->applyModeratorEdits($claim, $dto);
            // A town without an id has just been created and is not in the cached suggestions yet.
            $townCreated = $claim->getTown() !== null && $claim->getTown()->getId() === null;
        }

        $player = match (true) {
            !$claim->isNew() => $this->resolveExistingPlayer($claim),
            $dto->playerId !== null => $this->mergeIntoExistingPlayer($claim, $dto->playerId),
            default => $this->createPlayer($claim),
        };

        $claim->getUser()->setPlayer($player);
        $claim->setStatus(PlayerClaimStatus::Approved);
        $this->em->flush();

        $this->claimRepository->rejectOtherPendingClaims($claim);

        $tags = [CacheTag::ModerationCounts->value];

        if ($isNewPlayerClaim && $dto->playerId !== null) {
            // An existing player was changed, so everything cached about them is stale.
            $tags[] = CacheTag::player($player->getId());
            $tags[] = CacheTag::playerSquad($player->getId());
        }

        if ($townCreated) {
            $tags[] = CacheTag::Towns->value;
        }

        $this->cache->invalidateTags($tags);
    }

    /**
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function reject(int $id): void
    {
        $claim = $this->findPendingClaim($id);
        $claim->setStatus(PlayerClaimStatus::Rejected);
        $this->em->flush();

        $this->cache->invalidateTags([CacheTag::ModerationCounts->value]);
    }

    /**
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function claimExisting(ClaimExistingRequestDTO $dto, User $user): void
    {
        if ($user->getPlayer() !== null || $this->claimRepository->hasPendingClaim($user)) {
            throw new PlayerClaimException('common.error');
        }

        $player = $this->playerRepository->find($dto->playerId);

        if ($player === null || $this->userRepository->findOneBy(['player' => $player]) !== null) {
            throw new PlayerClaimException('common.not_found');
        }

        $claim = new PlayerClaim();
        $claim->setUser($user);
        $claim->setPlayer($player);
        $claim->setLastName($player->getLastName());

        $this->em->persist($claim);
        $this->em->flush();

        $this->cache->invalidateTags([CacheTag::ModerationCounts->value]);
    }

    /**
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function claimNew(ClaimNewRequestDTO $dto, User $user): void
    {
        if ($user->getPlayer() !== null || $this->claimRepository->hasPendingClaim($user)) {
            throw new PlayerClaimException('common.error');
        }

        $claim = new PlayerClaim();
        $claim->setUser($user);
        $claim->setLastName($dto->lastName);
        $claim->setFirstName($dto->firstName);
        $claim->setPatronymic($dto->patronymic);

        if ($dto->townId !== null) {
            $town = $this->townRepository->find($dto->townId);
            if ($town === null) {
                throw new PlayerClaimException('venue.error.town_not_found');
            }
            $claim->setTown($town);
        } elseif ($dto->townName !== null && $dto->townName !== '') {
            $claim->setTownName($dto->townName);
            $claim->setCountry($this->resolveClaimCountry($dto->countryId));
        }

        $this->em->persist($claim);
        $this->em->flush();

        $this->cache->invalidateTags([CacheTag::ModerationCounts->value]);
    }

    /**
     * @throws PlayerClaimException
     */
    private function resolveClaimCountry(?int $countryId): Country
    {
        if ($countryId === null) {
            throw new PlayerClaimException('player_claim.country_required');
        }

        return $this->countryRepository->find($countryId)
            ?? throw new PlayerClaimException('player_claim.country_not_found');
    }

    private function findPendingClaim(int $id): PlayerClaim
    {
        $claim = $this->claimRepository->find($id);

        if ($claim === null || $claim->getStatus() !== PlayerClaimStatus::Pending) {
            throw new PlayerClaimException('Claim not found or already processed.');
        }

        return $claim;
    }

    private function resolveTown(?string $townName, PlayerClaim $claim): ?Town
    {
        if ($townName === null || $townName === '') {
            return null;
        }

        $country = $this->resolveCountry($claim);
        if ($country === null) {
            return null;
        }

        $existing = $this->townRepository->findOneBy(['name' => $townName, 'country' => $country]);
        if ($existing !== null) {
            return $existing;
        }

        $town = new Town();
        $town->setName($townName);
        $town->setCountry($country);
        $this->em->persist($town);

        return $town;
    }

    private function resolveCountry(PlayerClaim $claim): ?Country
    {
        return $claim->getCountry() ?? $claim->getTown()?->getCountry();
    }

    private function createPlayer(PlayerClaim $claim): Player
    {
        $player = new Player();
        $player->setLastName($claim->getLastName());
        $player->setFirstName($claim->getFirstName() ?? '');
        $player->setPatronymic($claim->getPatronymic());
        $player->setTown($claim->getTown());
        $this->em->persist($player);

        return $player;
    }

    /**
     * Applies the values the moderator corrected in the claim row (names, patronymic,
     * country, town). Empty values keep what the user submitted.
     *
     * @param PlayerClaim $claim
     * @param PlayerClaimApproveRequestDTO $dto
     * @throws PlayerClaimException
     */
    private function applyModeratorEdits(PlayerClaim $claim, PlayerClaimApproveRequestDTO $dto): void
    {
        if ($dto->lastName !== null && $dto->lastName !== '') {
            $claim->setLastName($dto->lastName);
        }

        if ($dto->firstName !== null && $dto->firstName !== '') {
            $claim->setFirstName($dto->firstName);
        }

        if ($dto->patronymic !== null && $dto->patronymic !== '') {
            $claim->setPatronymic($dto->patronymic);
        }

        if ($dto->countryId !== null) {
            $country = $this->countryRepository->find($dto->countryId)
                ?? throw new PlayerClaimException('player_claim.country_not_found');

            // A town chosen by the user belongs to the old country, so it no longer applies.
            if ($claim->getTown() !== null && $claim->getTown()->getCountry()->getId() !== $country->getId()) {
                $claim->setTown(null);
            }

            $claim->setCountry($country);
        }

        $townName = $dto->townName ?? $claim->getTown()?->getName() ?? $claim->getTownName();

        if ($townName !== null && $townName !== '' && $this->resolveCountry($claim) === null) {
            throw new PlayerClaimException('player_claim.country_required');
        }

        $claim->setTown($this->resolveTown($townName, $claim));
    }

    /**
     * Links a "new player" claim to an already existing player without an account.
     * The data submitted by the user (and edited by the moderator) overwrites the
     * player's names, patronymic and town; empty values leave the stored ones untouched.
     *
     * @param PlayerClaim $claim
     * @param int $playerId
     * @return Player
     * @throws PlayerClaimException
     */
    private function mergeIntoExistingPlayer(PlayerClaim $claim, int $playerId): Player
    {
        $player = $this->playerRepository->find($playerId)
            ?? throw new PlayerClaimException('common.not_found');

        if ($this->userRepository->findOneBy(['player' => $player]) !== null) {
            throw new PlayerClaimException('Player is already claimed.');
        }

        if ($claim->getLastName() !== '') {
            $player->setLastName($claim->getLastName());
        }

        if ($claim->getFirstName() !== null && $claim->getFirstName() !== '') {
            $player->setFirstName($claim->getFirstName());
        }

        if ($claim->getPatronymic() !== null && $claim->getPatronymic() !== '') {
            $player->setPatronymic($claim->getPatronymic());
        }

        if ($claim->getTown() !== null) {
            $player->setTown($claim->getTown());
        }

        $claim->setPlayer($player);

        return $player;
    }

    private function resolveExistingPlayer(PlayerClaim $claim): Player
    {
        $player = $claim->getPlayer();

        if ($this->userRepository->findOneBy(['player' => $player]) !== null) {
            throw new PlayerClaimException('Player is already claimed.');
        }

        return $player;
    }
}
