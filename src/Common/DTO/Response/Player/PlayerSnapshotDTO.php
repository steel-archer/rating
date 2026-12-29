<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Player;

/**
 * Stored data of a player as it is now: the person a claim is about or a look-alike of the person.
 */
final readonly class PlayerSnapshotDTO
{
    public function __construct(
        public int $id,
        public string $fullName,
        public string $lastName,
        public string $firstName,
        public ?string $patronymic,
        public ?int $townId,
        public ?string $townName,
        public ?int $countryId,
        public ?string $countryName,
        public bool $hasUser,
        /** Unix time of the last change of the player: a moderator's decision is valid only for this version. */
        public int $version,
    ) {
    }
}
