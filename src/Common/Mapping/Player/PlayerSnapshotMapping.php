<?php

declare(strict_types=1);

namespace App\Common\Mapping\Player;

use App\Common\DTO\Response\Player\PlayerSnapshotDTO;
use App\Common\Entity\Player;
use App\Common\Mapping\AsMapper;
use App\Common\Mapping\MappingInterface;

#[AsMapper(source: Player::class, destination: PlayerSnapshotDTO::class)]
final class PlayerSnapshotMapping implements MappingInterface
{
    /**
     * @param Player $source
     * @return PlayerSnapshotDTO
     */
    public function map(mixed $source, string $destinationClass, array $context = []): object
    {
        $town = $source->getTown();

        return new $destinationClass(
            id: $source->getId(),
            fullName: $source->getFullName(),
            lastName: $source->getLastName(),
            firstName: $source->getFirstName(),
            patronymic: $source->getPatronymic(),
            townId: $town?->getId(),
            townName: $town?->getName(),
            countryId: $town?->getCountry()->getId(),
            countryName: $town?->getCountry()->getName(),
            hasUser: $source->hasUser(),
            version: $source->getUpdatedAt()->getTimestamp(),
        );
    }
}
