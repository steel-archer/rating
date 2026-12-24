<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\DTO\ResolvedPlayerDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use UnexpectedValueException;

/**
 * Finds the resolved person for a name written in a source file. Namesakes are told apart by the team.
 */
final class PlayerLookup
{
    /**
     * @var array<string, list<int>> name key => indexes of the players that were written this way
     */
    private array $indexBySpelling = [];

    /**
     * @var list<ResolvedPlayerDTO>
     */
    private array $players;

    public function __construct(
        PlayerResolutionDTO $resolution,
        private readonly PersonNameCleaner $cleaner,
        private readonly ImportTextNormalizer $normalizer,
    ) {
        $this->players = $resolution->players;
        foreach ($this->players as $index => $player) {
            foreach ($player->spellings as $spelling) {
                $this->indexBySpelling[$this->normalizer->nameKey($spelling)][] = $index;
            }
        }
    }

    /**
     * @return list<ResolvedPlayerDTO>
     */
    public function players(): array
    {
        return $this->players;
    }

    /**
     * @return int index in players()
     *
     * @throws UnexpectedValueException
     */
    public function indexOf(string $rawName, ?string $teamName): int
    {
        $spelling = $this->cleaner->clean($rawName)->name;
        $candidates = array_values(array_unique($this->indexBySpelling[$this->normalizer->nameKey($spelling)] ?? []));
        if (count($candidates) > 1 && $teamName !== null) {
            $candidates = array_values(array_filter(
                $candidates,
                fn(int $index): bool => in_array($teamName, $this->players[$index]->teams, true),
            ));
        }
        if (count($candidates) !== 1) {
            throw new UnexpectedValueException(
                '"' . $rawName . '"' . ($teamName === null ? '' : ' (' . $teamName . ')')
                . ' is ' . ($candidates === [] ? 'not found among the resolved people.' : 'ambiguous: several people with this name.'),
            );
        }

        return $candidates[0];
    }
}
