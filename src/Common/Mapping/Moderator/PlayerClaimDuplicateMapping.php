<?php

declare(strict_types=1);

namespace App\Common\Mapping\Moderator;

use App\Common\DTO\Response\Moderator\PlayerClaimDuplicateDTO;
use App\Common\Entity\Player;
use App\Common\Mapping\AsMapper;
use App\Common\Mapping\MappingInterface;

#[AsMapper(source: Player::class, destination: PlayerClaimDuplicateDTO::class)]
final class PlayerClaimDuplicateMapping implements MappingInterface
{
    /**
     * @param Player $source
     * @return PlayerClaimDuplicateDTO
     */
    public function map(mixed $source, string $destinationClass, array $context = []): object
    {
        return new $destinationClass(
            id: $source->getId(),
            fullName: $source->getFullName(),
            townName: $source->getTown()?->getName(),
        );
    }
}
