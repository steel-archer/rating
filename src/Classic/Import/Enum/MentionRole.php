<?php

declare(strict_types=1);

namespace App\Classic\Import\Enum;

enum MentionRole: string
{
    case Captain = 'captain';
    case Player = 'player';

    /**
     * Listed in the substitutes cell of a game squad. A substitute is a player who played.
     */
    case Substitute = 'substitute';

    /**
     * Organizer, editor, jury member, host, venue representative.
     */
    case Official = 'official';
}
