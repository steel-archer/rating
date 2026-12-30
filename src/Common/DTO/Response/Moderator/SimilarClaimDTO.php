<?php

declare(strict_types=1);

namespace App\Common\DTO\Response\Moderator;

/**
 * Another pending "new player" claim that looks like it describes the same person.
 */
final readonly class SimilarClaimDTO
{
    public function __construct(
        public int $id,
        public string $userEmail,
        public string $fullName,
    ) {
    }
}
