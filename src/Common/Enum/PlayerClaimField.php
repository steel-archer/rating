<?php

declare(strict_types=1);

namespace App\Common\Enum;

/**
 * Player data a moderator can accept or skip when approving a claim.
 *
 * The country is not listed: a player stores only a town and the country is derived from it,
 * so the town (together with its country) is a single decision.
 */
enum PlayerClaimField: string
{
    case LastName = 'lastName';
    case FirstName = 'firstName';
    case Patronymic = 'patronymic';
    case Town = 'town';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn(self $field): string => $field->value, self::cases());
    }
}
