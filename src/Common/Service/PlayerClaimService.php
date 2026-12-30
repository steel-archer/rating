<?php

declare(strict_types=1);

namespace App\Common\Service;

use App\Common\DTO\Request\PlayerClaimApproveRequestDTO;
use App\Common\DTO\Request\PlayerClaimRequestDTO;
use App\Common\DTO\Response\Player\PlayerFieldChangeDTO;
use App\Common\Entity\Country;
use App\Common\Entity\Player;
use App\Common\Entity\PlayerChange;
use App\Common\Entity\PlayerClaim;
use App\Common\Entity\Town;
use App\Common\Enum\PlayerClaimField;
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
     * Approves a claim: creates a new player, or links the user to an existing one. For an existing
     * player the claim carries a proposal of corrected data, and the moderator decides which of its
     * fields are applied ({@see PlayerClaimApproveRequestDTO::$applyFields}).
     *
     * @param int $id
     * @param PlayerClaimApproveRequestDTO $dto
     * @param User|null $moderator who approves the claim, recorded in the log of player data changes
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function approve(
        int $id,
        PlayerClaimApproveRequestDTO $dto = new PlayerClaimApproveRequestDTO(),
        ?User $moderator = null,
    ): void {
        $claim = $this->findPendingClaim($id);

        if ($claim->getUser()->getPlayer() !== null) {
            throw new PlayerClaimException('User already has a player.');
        }

        if ($dto->playerId !== null && !$claim->isNew()) {
            throw new PlayerClaimException('common.error');
        }

        $this->applyModeratorEdits($claim, $dto);

        $player = match (true) {
            !$claim->isNew() => $this->resolveExistingPlayer($claim),
            $dto->playerId !== null => $this->resolveClaimablePlayer($dto->playerId),
            default => null,
        };

        if ($player === null) {
            $player = $this->createPlayer($claim);
            $changes = [];
        } else {
            $this->assertPlayerNotChanged($player, $dto);
            $changes = $this->applyClaimToPlayer($claim, $player, $dto);
            $claim->setPlayer($player);
            $this->discardUnusedNewTown($claim, $player);
        }

        // A town without an id has just been created and is not in the cached suggestions yet.
        $townCreated = $claim->getTown() !== null && $claim->getTown()->getId() === null;

        $claim->getUser()->setPlayer($player);
        $claim->setStatus(PlayerClaimStatus::Approved);
        // Saved together with the approval, so a change never goes unrecorded.
        $this->recordChanges($claim, $player, $changes, $moderator);

        $this->em->flush();
        $this->claimRepository->rejectOtherPendingClaims($claim);

        $tags = [CacheTag::ModerationCounts->value];

        if ($changes !== []) {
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
     * Saves the user's claim. With a player id the user claims to be that existing player and the submitted
     * values are corrections of the player's data, otherwise a new player is requested.
     *
     * @param PlayerClaimRequestDTO $dto
     * @param User $user
     * @throws InvalidArgumentException
     * @throws PlayerClaimException
     */
    public function submit(PlayerClaimRequestDTO $dto, User $user): void
    {
        if ($user->getPlayer() !== null || $this->claimRepository->hasPendingClaim($user)) {
            throw new PlayerClaimException('common.error');
        }

        $claim = new PlayerClaim();
        $claim->setUser($user);
        $claim->setLastName($dto->lastName);
        $claim->setFirstName($dto->firstName);
        $claim->setPatronymic($dto->patronymic !== '' ? $dto->patronymic : null);

        $player = null;

        if ($dto->playerId !== null) {
            $player = $this->playerRepository->find($dto->playerId);

            if ($player === null || $this->userRepository->findOneBy(['player' => $player]) !== null) {
                throw new PlayerClaimException('common.not_found');
            }

            $claim->setPlayer($player);
        }

        if ($dto->townId !== null) {
            $town = $this->townRepository->find($dto->townId);

            if ($town === null) {
                throw new PlayerClaimException('venue.error.town_not_found');
            }

            $claim->setTown($town);
        } elseif ($dto->townName !== null && $dto->townName !== '') {
            $claim->setTownName($dto->townName);
            $claim->setCountry($this->resolveClaimCountry($dto->countryId));
        } elseif ($player !== null && $dto->countryId !== null) {
            // The country is stored only through the town, so another country without a town would be lost.
            if ($dto->countryId !== $player->getTown()?->getCountry()->getId()) {
                throw new PlayerClaimException('player_claim.town_required');
            }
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
     * country, town). Empty values keep what the user submitted, except the patronymic:
     * an empty string removes it, so a claim can say that the person has none.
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

        if ($dto->patronymic !== null) {
            $claim->setPatronymic($dto->patronymic !== '' ? $dto->patronymic : null);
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

        // An empty town (not null) removes the town of the claim: the claim can say that the person has none.
        $townName = $dto->townName === ''
            ? null
            : ($dto->townName ?? $claim->getTown()?->getName() ?? $claim->getTownName());

        if ($townName !== null && $townName !== '' && $this->resolveCountry($claim) === null) {
            throw new PlayerClaimException('player_claim.country_required');
        }

        $claim->setTown($this->resolveTown($townName, $claim));

        if ($dto->townName === '') {
            $claim->setTownName(null);
        }
    }

    /**
     * The moderator decided looking at the player's data of some moment. If the player has been changed
     * since (for example by another approved claim), applying the claim would overwrite unseen values.
     *
     * @throws PlayerClaimException
     */
    private function assertPlayerNotChanged(Player $player, PlayerClaimApproveRequestDTO $dto): void
    {
        if ($dto->playerVersion !== null && $dto->playerVersion !== $player->getUpdatedAt()->getTimestamp()) {
            throw new PlayerClaimException('player_claim.player_changed');
        }
    }

    /**
     * A player a "new player" claim is linked to instead of creating a duplicate.
     *
     * @throws PlayerClaimException
     */
    private function resolveClaimablePlayer(int $playerId): Player
    {
        $player = $this->playerRepository->find($playerId)
            ?? throw new PlayerClaimException('common.not_found');

        if ($this->userRepository->findOneBy(['player' => $player]) !== null) {
            throw new PlayerClaimException('Player is already claimed.');
        }

        return $player;
    }

    /**
     * @throws PlayerClaimException
     */
    private function resolveExistingPlayer(PlayerClaim $claim): Player
    {
        $player = $claim->getPlayer();

        if ($this->userRepository->findOneBy(['player' => $player]) !== null) {
            throw new PlayerClaimException('Player is already claimed.');
        }

        return $player;
    }

    /**
     * Copies the values the moderator accepted from the claim to the player and reports what changed.
     * Empty claim values never erase the stored ones. A claim that has no first name was submitted
     * before claims carried corrections: its last name is only a copy of the player's name taken
     * at that moment, so it must not overwrite anything.
     *
     * @param PlayerClaim $claim
     * @param Player $player
     * @param PlayerClaimApproveRequestDTO $dto
     * @return list<PlayerFieldChangeDTO>
     * @throws PlayerClaimException
     */
    private function applyClaimToPlayer(PlayerClaim $claim, Player $player, PlayerClaimApproveRequestDTO $dto): array
    {
        if ($claim->getPlayer() !== null && $claim->getFirstName() === null) {
            return [];
        }

        $applyTown = $dto->shouldApply(PlayerClaimField::Town);

        // The country is stored only through the town, so a new country without a town would be lost.
        if (
            $applyTown
            && $claim->getTown() === null
            && $claim->getCountry() !== null
            && $claim->getCountry()->getId() !== $player->getTown()?->getCountry()->getId()
        ) {
            throw new PlayerClaimException('player_claim.town_required');
        }

        $changes = [];

        $lastName = $claim->getLastName();

        if ($dto->shouldApply(PlayerClaimField::LastName) && $lastName !== '' && $lastName !== $player->getLastName()) {
            $changes[] = new PlayerFieldChangeDTO(PlayerClaimField::LastName, $player->getLastName(), $lastName);
            $player->setLastName($lastName);
        }

        $firstName = $claim->getFirstName();

        if (
            $dto->shouldApply(PlayerClaimField::FirstName)
            && $firstName !== null
            && $firstName !== ''
            && $firstName !== $player->getFirstName()
        ) {
            $changes[] = new PlayerFieldChangeDTO(PlayerClaimField::FirstName, $player->getFirstName(), $firstName);
            $player->setFirstName($firstName);
        }

        // A user who picked the player has seen the stored patronymic, so an empty value means "has none".
        // A new claim linked by a moderator never saw it, so an empty value there says nothing.
        $patronymic = $claim->getPatronymic();
        $clearable = $claim->getPlayer() !== null;

        if (
            $dto->shouldApply(PlayerClaimField::Patronymic)
            && ($patronymic !== null || $clearable)
            && $patronymic !== $player->getPatronymic()
        ) {
            $changes[] = new PlayerFieldChangeDTO(PlayerClaimField::Patronymic, $player->getPatronymic(), $patronymic);
            $player->setPatronymic($patronymic);
        }

        $town = $claim->getTown();

        if ($applyTown && $town !== null && ($town->getId() === null || $town->getId() !== $player->getTown()?->getId())) {
            $changes[] = new PlayerFieldChangeDTO(PlayerClaimField::Town, $player->getTown()?->getName(), $town->getName());
            $player->setTown($town);
        } elseif ($applyTown && $town === null && $clearable && $player->getTown() !== null) {
            // The user picked the player and left the town empty: the person has no town (and so no country).
            $changes[] = new PlayerFieldChangeDTO(PlayerClaimField::Town, $player->getTown()->getName(), null);
            $player->setTown(null);
        }

        return $changes;
    }

    /**
     * A town typed by the user is created while the claim is being prepared. If the moderator did not
     * accept the town for the player, it must not stay in the directory as an unused record.
     */
    private function discardUnusedNewTown(PlayerClaim $claim, Player $player): void
    {
        $town = $claim->getTown();

        if ($town === null || $town->getId() !== null || $player->getTown() === $town) {
            return;
        }

        $this->em->detach($town);
        $claim->setTown(null);
    }

    /**
     * Records which player values were changed by an approved claim, so a wrong approval can be undone.
     *
     * @param PlayerClaim $claim
     * @param Player $player
     * @param list<PlayerFieldChangeDTO> $changes
     * @param User|null $moderator
     */
    private function recordChanges(PlayerClaim $claim, Player $player, array $changes, ?User $moderator): void
    {
        foreach ($changes as $change) {
            $this->em->persist(
                (new PlayerChange())
                    ->setPlayer($player)
                    ->setClaim($claim)
                    ->setModerator($moderator === null ? null : $this->em->getReference(User::class, $moderator->getId()))
                    ->setField($change->field)
                    ->setOldValue($change->oldValue)
                    ->setNewValue($change->newValue),
            );
        }
    }
}
