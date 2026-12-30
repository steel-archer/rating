<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Player;

use App\Common\Enum\PlayerClaimField;

/**
 * A single value of a player that was changed by an approved claim.
 */
final readonly class PlayerFieldChangeDTO
{
    public function __construct(
        public PlayerClaimField $field,
        public ?string $oldValue,
        public ?string $newValue,
    ) {
    }
}
