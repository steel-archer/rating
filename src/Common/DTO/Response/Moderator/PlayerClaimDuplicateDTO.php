<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Moderator;

/**
 * An existing player without an account that looks like the person in a "new player" claim.
 */
final readonly class PlayerClaimDuplicateDTO
{
    public function __construct(
        public int $id,
        public string $fullName,
        public ?string $townName,
    ) {
    }
}
