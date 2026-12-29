<?php

declare(strict_types=1);

namespace App\Common\Mapping\Moderator;

use App\Common\DTO\Request\PlayerSimilarityQueryDTO;
use App\Common\Entity\PlayerClaim;
use App\Common\Mapping\AsMapper;
use App\Common\Mapping\MappingInterface;

#[AsMapper(source: PlayerClaim::class, destination: PlayerSimilarityQueryDTO::class)]
final class PlayerClaimSimilarityQueryMapping implements MappingInterface
{
    /**
     * @param PlayerClaim $source
     * @return PlayerSimilarityQueryDTO
     */
    public function map(mixed $source, string $destinationClass, array $context = []): object
    {
        return new $destinationClass(
            lastName: $source->getLastName(),
            firstName: $source->getFirstName() ?? '',
            patronymic: $source->getPatronymic(),
            townName: $source->getTown()?->getName() ?? $source->getTownName(),
        );
    }
}
