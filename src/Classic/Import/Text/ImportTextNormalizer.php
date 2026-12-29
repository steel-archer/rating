<?php

declare(strict_types=1);

namespace App\Classic\Import\Text;

use App\Common\Helper\NameNormalizer;

/**
 * Normalization of free text taken from the historical import sources.
 */
final readonly class ImportTextNormalizer
{
    private const string OUTER_QUOTES = " \"«»“”„";

    /**
     * Dash kinds become "-".
     */
    private const array UNIFIED_CHARACTERS = [
        '–' => '-',
        '—' => '-',
        '−' => '-',
    ];

    /**
     * Trims the value and collapses any run of whitespace (including NBSP) into one space.
     */
    public function collapseSpaces(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $value));
    }

    /**
     * Key that makes only trivial differences between team names disappear:
     * case, extra spaces, apostrophe kind, dash length and outer quotes.
     * Anything else (for example "№ 29" vs "№29") stays different on purpose,
     * such variants are agreed with the project owner one by one.
     */
    public function teamKey(string $name): string
    {
        return mb_trim($this->nameKey($name), self::OUTER_QUOTES);
    }

    /**
     * Key of a person's name or any other text: case, spaces, apostrophe kind and
     * dash length do not matter.
     */
    public function nameKey(string $text): string
    {
        $normalized = NameNormalizer::normalizeApostrophes($this->collapseSpaces($text)) ?? '';

        return strtr(mb_strtolower($normalized), self::UNIFIED_CHARACTERS);
    }
}
