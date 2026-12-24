<?php

declare(strict_types=1);

namespace App\Classic\Import\Enum;

enum NameOrderConfidence: string
{
    /**
     * The order follows from a patronymic or from names known for sure.
     */
    case Certain = 'certain';

    /**
     * The order was guessed from the endings of the words only.
     */
    case Guessed = 'guessed';

    /**
     * The order cannot be told, a decision is needed.
     */
    case Unresolved = 'unresolved';
}
