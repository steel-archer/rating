<?php

declare(strict_types=1);

namespace App\Common\Mapping\Player;

use App\Common\DTO\Response\Player\PlayerSnapshotDTO;
use App\Common\Mapping\AsMapper;
use App\Common\Mapping\MappingInterface;

/**
 * A player row selected without an account (the claim search lists only such players).
 */
#[AsMapper(source: 'array', destination: PlayerSnapshotDTO::class)]
final class PlayerSnapshotRowMapping implements MappingInterface
{
    /**
     * @param array<string, mixed> $source
     * @return PlayerSnapshotDTO
     */
    public function map(mixed $source, string $destinationClass, array $context = []): object
    {
        return new $destinationClass(
            id: $source['id'],
            fullName: trim($source['fullName']),
            lastName: $source['lastName'],
            firstName: $source['firstName'],
            patronymic: $source['patronymic'],
            townId: $source['townId'],
            townName: $source['townName'],
            countryId: $source['countryId'],
            countryName: $source['countryName'],
            hasUser: false,
            version: $source['updatedAt']->getTimestamp(),
        );
    }
}
