<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\CleanedNameDTO;
use App\Classic\Import\Text\ImportTextNormalizer;

/**
 * People write extra things next to a name: "(айді 20298)", "(другий капітан)",
 * a bare rating id. The extras are cut off, the rating id is kept: it will help to
 * match the same player in the data of rating.chgk.info later.
 */
final readonly class PersonNameCleaner
{
    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    public function clean(string $raw): CleanedNameDTO
    {
        $raw = $this->normalizer->collapseSpaces($raw);

        $notes = [];
        $ratingId = null;
        if (preg_match_all('/\(([^)]*)(?:\)|$)/u', $raw, $matches) > 0) {
            foreach ($matches[1] as $note) {
                $notes[] = $this->normalizer->collapseSpaces($note);
                if ($ratingId === null && preg_match('/(?:айді|ід|id)\D*(\d+)/iu', $note, $idMatch) === 1) {
                    $ratingId = (int) $idMatch[1];
                }
            }
        }

        $text = (string) preg_replace('/\([^)]*(?:\)|$)/u', ' ', $raw);
        if (preg_match('/(?<!\S)(\d+)(?!\S)/u', $text, $idMatch) === 1) {
            $ratingId ??= (int) $idMatch[1];
        }
        $text = (string) preg_replace('/(?<!\S)\d+(?!\S)/u', ' ', $text);

        $notes = array_values(array_filter($notes, static fn(string $note): bool => $note !== ''));

        return new CleanedNameDTO(
            $raw,
            $this->normalizer->collapseSpaces($text),
            $ratingId !== null && $ratingId > 0 ? $ratingId : null,
            $notes === [] ? null : implode('; ', $notes),
        );
    }
}
