<?php

declare(strict_types=1);

namespace App\Common\Helper;

final class LikeEscape
{
    public static function contains(string $value): string
    {
        return '%' . self::escape($value) . '%';
    }

    public static function startsWith(string $value): string
    {
        return self::escape($value) . '%';
    }

    /**
     * An apostrophe becomes the wildcard for one character, so a name is found whichever
     * apostrophe it is typed and stored with: MySQL compares all of them as different characters.
     */
    private static function escape(string $value): string
    {
        $escaped = NameNormalizer::normalizeApostrophes(addcslashes($value, '%_\\')) ?? '';

        return str_replace(NameNormalizer::CANONICAL_APOSTROPHE, '_', $escaped);
    }
}
