<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A person of rating.chgk.info with the Ukrainian name to use and the database player he is.
 */
final readonly class ResolvedRatingPlayerDTO
{
    /**
     * @param int|null $existingId database player, null when a new player is needed
     * @param bool     $guessed    the name was translated by rules, nobody has confirmed it
     * @param int|null $sharedId   rating id of the first person with the same new name: they are one new player
     */
    public function __construct(
        public RatingPersonDTO $person,
        public PersonNameDTO $name,
        public ?int $existingId,
        public bool $guessed,
        public ?int $sharedId = null,
    ) {
    }
}
