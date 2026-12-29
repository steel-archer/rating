<?php

declare(strict_types=1);

namespace App\Common\Mapping\Moderator;

use App\Common\DTO\Response\Moderator\PlayerClaimDTO;
use App\Common\DTO\Response\Moderator\SimilarClaimDTO;
use App\Common\DTO\Response\Player\SimilarPlayerDTO;
use App\Common\Entity\PlayerClaim;
use App\Common\Mapping\AsMapper;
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
        $player = $source->getPlayer();
        $town = $source->getTown();
        $townName = $town?->getName() ?? $source->getTownName() ?? $player?->getTown()?->getName();

        $country = $source->getCountry() ?? $town?->getCountry() ?? $player?->getTown()?->getCountry();
        $countryName = $country?->getName();

        /** @var array<int, list<SimilarPlayerDTO>> $similarPlayers */
        $similarPlayers = $context['similarPlayers'] ?? [];
        /** @var array<int, list<SimilarClaimDTO>> $similarClaims */
        $similarClaims = $context['similarClaims'] ?? [];

        return new $destinationClass(
            id: $source->getId(),
            userEmail: $source->getUser()->getEmail(),
            isNew: $source->isNew(),
            playerId: $player?->getId(),
            playerName: $player?->getFullName(),
            playerHasUser: $player?->hasUser() ?? false,
            lastName: $source->getLastName(),
            firstName: $source->getFirstName(),
            patronymic: $source->getPatronymic(),
            townName: $townName,
            townId: $town?->getId(),
            townIsNew: $town === null && $townName !== null,
            countryName: $countryName,
            countryId: $country?->getId(),
            similarPlayers: $similarPlayers[$source->getId()] ?? [],
            similarClaims: $similarClaims[$source->getId()] ?? [],
        );
    }
}
