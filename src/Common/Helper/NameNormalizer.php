<?php

declare(strict_types=1);

namespace App\Common\Helper;

final class NameNormalizer
{
    /**
     * ASCII apostrophe (U+0027), the one of the Ukrainian keyboard layout. All accepted apostrophe
     * variants are normalized to this character so the same name is always stored with a single,
     * consistent apostrophe.
     */
    public const string CANONICAL_APOSTROPHE = "\u{0027}";

    /**
     * Other characters used as an apostrophe: modifier letter apostrophe (U+02BC, recommended by
     * Ukrainian orthography), right and left single quotation marks (U+2019 and U+2018, Word and
     * phones), grave and acute accents (U+0060 and U+00B4, typed by mistake) and modifier letter
     * vertical line (U+02C8, a stress mark).
     */
    private const array APOSTROPHE_VARIANTS = [
        "\u{02BC}",
        "\u{2019}",
        "\u{2018}",
        "\u{0060}",
        "\u{00B4}",
        "\u{02C8}",
    ];

    public static function normalizeApostrophes(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return str_replace(self::APOSTROPHE_VARIANTS, self::CANONICAL_APOSTROPHE, $value);
    }
}
