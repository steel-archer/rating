<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Moderator;

use App\Common\DTO\Response\Player\PlayerSnapshotDTO;

/**
 * A pending player claim for the moderator.
 *
 * The name, town and country fields hold the values to show in the editable inputs: what the user
 * submitted, and for a claim about an existing player the stored value where the user proposed nothing.
 */
final readonly class PlayerClaimDTO
{
    public function __construct(
        public int $id,
        public string $userEmail,
        public ?string $telegram,
        public ?string $facebook,
        public ?string $phone,
        public bool $isNew,
        /** The existing player the claim is about, null for a "new player" claim. */
        public ?PlayerSnapshotDTO $target,
        /** False for a claim submitted before claims carried corrections: it proposes nothing. */
        public bool $hasProposal,
        /**
         * Values of {@see \App\Common\Enum\PlayerClaimField} where the proposal differs from the stored player.
         *
         * @var list<string>
         */
        public array $changedFields,
        /** Number of other pending claims about the same player. */
        public int $competingClaims,
        public string $lastName,
        public ?string $firstName,
        public ?string $patronymic,
        public ?string $townName,
        public ?int $townId,
        public bool $townIsNew,
        public ?string $countryName,
        public ?int $countryId,
        /** @var list<PlayerSnapshotDTO> */
        public array $similarPlayers = [],
        /** @var list<SimilarClaimDTO> */
        public array $similarClaims = [],
    ) {
    }
}
