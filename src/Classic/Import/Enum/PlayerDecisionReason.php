<?php

declare(strict_types=1);

namespace App\Classic\Import\Enum;

enum PlayerDecisionReason: string
{
    /**
     * The last name cannot be told from the first name.
     */
    case OrderUnclear = 'order unclear';

    /**
     * The same last and first name come with different patronymics.
     */
    case PatronymicConflict = 'patronymic conflict';

    /**
     * The name looks like a player from the database but is not the same.
     */
    case NearExisting = 'looks like a player in the database';

    /**
     * Several players in the database fit the name.
     */
    case AmbiguousExisting = 'several players in the database';

    /**
     * The name looks like another name found in the sources.
     */
    case NearSource = 'looks like another name in the sources';
}
