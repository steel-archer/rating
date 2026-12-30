<?php

declare(strict_types=1);

namespace App\Common\Mapping\Moderator;

use App\Common\DTO\Response\Moderator\PlayerClaimDTO;
use App\Common\DTO\Response\Moderator\SimilarClaimDTO;
use App\Common\DTO\Response\Player\PlayerSnapshotDTO;
use App\Common\Entity\PlayerClaim;
use App\Common\Enum\PlayerClaimField;
use App\Common\Mapping\AsMapper;
use App\Common\Mapping\Mapper;
use App\Common\Mapping\MappingInterface;

#[AsMapper(source: PlayerClaim::class, destination: PlayerClaimDTO::class)]
final class PlayerClaimMapping implements MappingInterface
{
    /**
     * @param PlayerClaim $source
     * @return PlayerClaimDTO
     */
    public function map(mixed $source, string $destinationClass, array $context = []): object
    {
        /** @var Mapper $mapper */
        $mapper = $context['mapper'];
        /** @var array<int, list<PlayerSnapshotDTO>> $similarPlayers */
        $similarPlayers = $context['similarPlayers'] ?? [];
        /** @var array<int, list<SimilarClaimDTO>> $similarClaims */
        $similarClaims = $context['similarClaims'] ?? [];
        /** @var array<int, int> $claimsPerPlayer */
        $claimsPerPlayer = $context['claimsPerPlayer'] ?? [];

        $player = $source->getPlayer();
        $target = $player === null ? null : $mapper->map($player, PlayerSnapshotDTO::class);
        /** @var PlayerSnapshotDTO|null $target */
        $hasProposal = $player === null || $source->getFirstName() !== null;

        $town = $source->getTown();
        $townName = $town?->getName() ?? $source->getTownName();
        $country = $source->getCountry() ?? $town?->getCountry();
        $lastName = $source->getLastName();
        $firstName = $source->getFirstName();
        $patronymic = $source->getPatronymic();
        $townId = $town?->getId();
        $townIsNew = $town === null && $townName !== null;
        $countryName = $country?->getName();
        $countryId = $country?->getId();
        $changedFields = [];

        if ($target !== null) {
            // A claim without a proposal says nothing, so its inputs start with the stored values.
            // A claim with a proposal is taken as it is: a missing patronymic or town means the person has none.
            if (!$hasProposal) {
                $lastName = $target->lastName;
                $firstName ??= $target->firstName;
                $patronymic = $target->patronymic;
                $townName = $target->townName;
                $townId = $target->townId;
                $countryName = $target->countryName;
                $countryId = $target->countryId;
            }

            $changedFields = $this->changedFields($target, $lastName, $firstName, $patronymic, $townName, $townId, $countryId);
        }

        return new $destinationClass(
            id: $source->getId(),
            userEmail: $source->getUser()->getEmail(),
            telegram: $source->getUser()->getTelegram(),
            facebook: $source->getUser()->getFacebook(),
            phone: $source->getUser()->getPhone(),
            isNew: $source->isNew(),
            target: $target,
            hasProposal: $hasProposal,
            changedFields: $changedFields,
            competingClaims: $player === null ? 0 : max(0, ($claimsPerPlayer[$player->getId()] ?? 1) - 1),
            lastName: $lastName,
            firstName: $firstName,
            patronymic: $patronymic,
            townName: $townName,
            townId: $townId,
            townIsNew: $townIsNew,
            countryName: $countryName,
            countryId: $countryId,
            similarPlayers: $similarPlayers[$source->getId()] ?? [],
            similarClaims: $similarClaims[$source->getId()] ?? [],
        );
    }

    /**
     * @return list<string>
     */
    private function changedFields(
        PlayerSnapshotDTO $target,
        string $lastName,
        ?string $firstName,
        ?string $patronymic,
        ?string $townName,
        ?int $townId,
        ?int $countryId,
    ): array {
        $changed = [];

        if ($lastName !== '' && $lastName !== $target->lastName) {
            $changed[] = PlayerClaimField::LastName->value;
        }

        if ($firstName !== null && $firstName !== '' && $firstName !== $target->firstName) {
            $changed[] = PlayerClaimField::FirstName->value;
        }

        if (($patronymic ?? '') !== ($target->patronymic ?? '')) {
            $changed[] = PlayerClaimField::Patronymic->value;
        }

        // Without a town the stored one is removed. A typed town (no id yet) is a change,
        // and so is a town that moved to another country.
        $townChanged = ($townName ?? '') === ''
            ? $target->townId !== null
            : ($townId === null || $townId !== $target->townId);

        if ($townChanged || ($countryId !== null && $countryId !== $target->countryId)) {
            $changed[] = PlayerClaimField::Town->value;
        }

        return $changed;
    }
}
