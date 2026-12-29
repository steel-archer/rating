<?php

declare(strict_types=1);

namespace App\Classic\DTO\Request\Session;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class AddDateRequestDTO
{
    public function __construct(
        #[Assert\NotBlank(message: 'session_claim.error.date_required')]
        #[Assert\Date]
        public ?string $playedAt = null,
    ) {
    }
}
