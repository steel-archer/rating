<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Player;

/**
 * An existing player that looks like the person described by a claim or a search form.
 */
final readonly class SimilarPlayerDTO
{
    public function __construct(
        public int $id,
        public string $fullName,
        public ?string $townName,
        public bool $hasUser,
    ) {
    }
}
