<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A name from a source file without the annotations people add next to it.
 */
final readonly class CleanedNameDTO
{
    /**
     * @param string      $raw       the text as written in the source (spaces collapsed)
     * @param string      $name      the name only: no brackets, no numbers
     * @param int|null    $ratingId  rating.chgk.info player id found next to the name
     * @param string|null $note      text found in brackets, for example "другий капітан"
     */
    public function __construct(
        public string $raw,
        public string $name,
        public ?int $ratingId,
        public ?string $note,
    ) {
    }
}
