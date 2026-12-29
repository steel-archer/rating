<?php

declare(strict_types=1);

namespace App\Common\Helper;

/**
 * Typo-tolerant comparison of person names (Levenshtein distance over Unicode letters).
 */
final class NameSimilarity
{
    /**
     * Upper bound for the number of edits still treated as a typo.
     */
    private const int MAX_TOLERANCE = 2;

    /**
     * One more edit is allowed for every this many letters of the longer name.
     */
    private const int LETTERS_PER_EDIT = 3;

    /**
     * Number of single-letter edits (insert, delete, replace) turning one name into the other.
     * Case, apostrophes, hyphens and spaces are ignored.
     */
    public static function distance(string $first, string $second): int
    {
        return self::lettersDistance(self::letters($first), self::letters($second));
    }

    /**
     * Names are similar when they differ by no more than a few letters; very short names must match exactly.
     */
    public static function isSimilar(string $first, string $second): bool
    {
        $left = self::letters($first);
        $right = self::letters($second);
        $leftCount = count($left);
        $rightCount = count($right);
        $tolerance = min(self::MAX_TOLERANCE, intdiv(max($leftCount, $rightCount), self::LETTERS_PER_EDIT));

        // The distance is never smaller than the difference of the lengths, so most pairs of
        // unrelated names are dismissed without the quadratic computation.
        if (abs($leftCount - $rightCount) > $tolerance) {
            return false;
        }

        return self::lettersDistance($left, $right) <= $tolerance;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function lettersDistance(array $left, array $right): int
    {
        $leftCount = count($left);
        $rightCount = count($right);

        if ($leftCount === 0 || $rightCount === 0) {
            return max($leftCount, $rightCount);
        }

        $previous = range(0, $rightCount);

        for ($i = 1; $i <= $leftCount; $i++) {
            $current = [$i];

            for ($j = 1; $j <= $rightCount; $j++) {
                $cost = $left[$i - 1] === $right[$j - 1] ? 0 : 1;
                $current[$j] = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);
            }

            $previous = $current;
        }

        return $previous[$rightCount];
    }

    /**
     * @return list<string>
     */
    private static function letters(string $value): array
    {
        $normalized = preg_replace('/[^\p{L}]/u', '', mb_strtolower($value)) ?? '';

        return mb_str_split($normalized);
    }
}
