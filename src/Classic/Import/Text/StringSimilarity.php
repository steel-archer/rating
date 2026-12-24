<?php

declare(strict_types=1);

namespace App\Classic\Import\Text;

/**
 * Ratcliff/Obershelp similarity (the algorithm behind Python's difflib ratio)
 * that works on Unicode characters, not bytes. Returns a value from 0 to 1.
 */
final readonly class StringSimilarity
{
    public function ratio(string $first, string $second): float
    {
        $firstChars = mb_str_split($first);
        $secondChars = mb_str_split($second);
        $total = count($firstChars) + count($secondChars);

        if ($total === 0) {
            return 1.0;
        }

        return 2 * $this->matchingCharacters($firstChars, $secondChars) / $total;
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     */
    private function matchingCharacters(array $first, array $second): int
    {
        if ($first === [] || $second === []) {
            return 0;
        }

        [$firstStart, $secondStart, $length] = $this->longestCommonBlock($first, $second);
        if ($length === 0) {
            return 0;
        }

        return $length
            + $this->matchingCharacters(
                array_slice($first, 0, $firstStart),
                array_slice($second, 0, $secondStart),
            )
            + $this->matchingCharacters(
                array_slice($first, $firstStart + $length),
                array_slice($second, $secondStart + $length),
            );
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     *
     * @return array{int, int, int} start in the first, start in the second, length
     */
    private function longestCommonBlock(array $first, array $second): array
    {
        $bestFirst = 0;
        $bestSecond = 0;
        $bestLength = 0;
        $previous = array_fill(0, count($second) + 1, 0);

        foreach ($first as $firstIndex => $firstChar) {
            $current = array_fill(0, count($second) + 1, 0);
            foreach ($second as $secondIndex => $secondChar) {
                if ($firstChar !== $secondChar) {
                    continue;
                }

                $current[$secondIndex + 1] = $previous[$secondIndex] + 1;
                if ($current[$secondIndex + 1] > $bestLength) {
                    $bestLength = $current[$secondIndex + 1];
                    $bestFirst = $firstIndex - $bestLength + 1;
                    $bestSecond = $secondIndex - $bestLength + 1;
                }
            }
            $previous = $current;
        }

        return [$bestFirst, $bestSecond, $bestLength];
    }
}
