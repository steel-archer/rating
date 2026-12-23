<?php

declare(strict_types=1);

namespace App\Classic\Import\Enum;

enum TeamTownStatus: string
{
    /**
     * Exactly one town was found in the directory.
     */
    case Resolved = 'resolved';

    /**
     * The only city of the team is not in the town directory.
     */
    case Missing = 'missing';

    /**
     * The sources disagree on the city, a decision is needed.
     */
    case Conflict = 'conflict';

    /**
     * The sources do not tell the city.
     */
    case Unknown = 'unknown';

    /**
     * Several towns with this name exist in the directory.
     */
    case Duplicate = 'duplicate';

    public function needsDecision(): bool
    {
        return $this !== self::Resolved;
    }
}
