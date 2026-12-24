<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Common\Repository\PlayerRepository;

/**
 * Players that are already in the database, as the import sees them.
 */
final readonly class ExistingPlayerProvider
{
    public function __construct(private PlayerRepository $playerRepository)
    {
    }

    /**
     * @return list<ExistingPlayerDTO>
     */
    public function all(): array
    {
        $players = [];
        foreach ($this->playerRepository->findAll() as $player) {
            $id = $player->getId();
            if ($id === null) {
                continue;
            }

            $players[] = new ExistingPlayerDTO(
                $id,
                new PersonNameDTO($player->getLastName(), $player->getFirstName(), $player->getPatronymic()),
            );
        }

        return $players;
    }
}
