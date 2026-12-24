<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * One person after all spellings found in the sources were merged.
 */
final readonly class ResolvedPlayerDTO
{
    /**
     * @param int|null     $existingId player id in the database, null for a new player
     * @param list<string> $spellings  distinct names as written in the sources (annotations removed)
     * @param list<string> $teams      teams the person is mentioned with
     * @param list<int>    $ratingIds  rating.chgk.info ids written next to the name
     * @param bool         $correctsExisting the owner gave the exact name of a database player: the player is renamed
     */
    public function __construct(
        public PersonNameDTO $name,
        public ?int $existingId,
        public array $spellings,
        public array $teams,
        public array $ratingIds,
        public int $mentionCount,
        public bool $correctsExisting = false,
    ) {
    }
}
