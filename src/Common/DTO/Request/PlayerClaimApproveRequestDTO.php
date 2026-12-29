<?php

declare(strict_types=1);

namespace App\Common\DTO\Request;

use App\Common\Helper\NameNormalizer;
use App\Common\Validator\UkrainianName;
use App\Common\Validator\UkrainianTownName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Moderator's decision on a pending claim. All fields are optional: an empty
 * value means "keep what the user submitted".
 */
final readonly class PlayerClaimApproveRequestDTO
{
    #[Assert\Length(max: 255)]
    #[UkrainianName]
    public ?string $patronymic;

    #[Assert\Length(max: 255)]
    #[UkrainianName]
    public ?string $lastName;

    #[Assert\Length(max: 255)]
    #[UkrainianName]
    public ?string $firstName;

    #[Assert\Length(max: 255)]
    #[UkrainianTownName]
    public ?string $townName;

    public function __construct(
        ?string $townName = null,
        ?string $patronymic = null,
        /**
         * Existing player without an account to link a "new player" claim to
         * instead of creating a duplicate.
         */
        #[Assert\Positive]
        public ?int $playerId = null,
        ?string $lastName = null,
        ?string $firstName = null,
        #[Assert\Positive]
        public ?int $countryId = null,
    ) {
        $this->patronymic = NameNormalizer::normalizeApostrophes($patronymic);
        $this->lastName = NameNormalizer::normalizeApostrophes($lastName);
        $this->firstName = NameNormalizer::normalizeApostrophes($firstName);
        $this->townName = NameNormalizer::normalizeApostrophes($townName);
    }
}
