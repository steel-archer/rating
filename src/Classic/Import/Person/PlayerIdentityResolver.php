<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\GuessedOrderDTO;
use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerDecisionDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\Enum\NameOrderConfidence;
use App\Classic\Import\Enum\PlayerDecisionReason;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;
use UnexpectedValueException;

/**
 * Turns the written names of the sources into people.
 *
 * Mentions of the same person are merged (same last and first name, the patronymic
 * is optional). A person is matched with a player from the database when the name fits
 * exactly. Nothing is guessed: unclear order of the words, a name that looks like
 * another name or like a database player, conflicting patronymics become decisions
 * for the project owner. The owner answers in player-mapping.csv.
 */
final readonly class PlayerIdentityResolver
{
    private const float FIRST_NAME_SIMILARITY = 0.8;

    private const float LAST_NAME_SIMILARITY = 0.85;

    public function __construct(
        private PersonNameCleaner $cleaner,
        private NameOrderResolver $orderResolver,
        private ImportTextNormalizer $normalizer,
        private StringSimilarity $similarity,
    ) {
    }

    /**
     * @param list<PersonMentionDTO>  $mentions
     * @param list<ExistingPlayerDTO> $existingPlayers
     * @param list<PlayerMappingDTO>  $mappings
     *
     * @throws UnexpectedValueException
     */
    public function resolve(array $mentions, array $existingPlayers, array $mappings): PlayerResolutionDTO
    {
        $existingById = [];
        foreach ($existingPlayers as $existing) {
            $existingById[$existing->id] = $existing;
        }

        $mappingIndex = $this->indexMappings($mappings, $existingById);

        $cleaned = [];
        $mappingOf = [];
        $namesToParse = [];
        foreach ($mentions as $index => $mention) {
            $cleaned[$index] = $this->cleaner->clean($mention->rawName);
            $mappingOf[$index] = $this->findMapping($mappingIndex, $cleaned[$index]->name, $mention->teamName);

            $mapping = $mappingOf[$index];
            if ($mapping === null || ($mapping->playerId === null && $mapping->name === null)) {
                $namesToParse[] = $cleaned[$index]->name;
            }
        }

        $orders = $this->orderResolver->resolve(
            $namesToParse,
            array_map(static fn(ExistingPlayerDTO $existing): PersonNameDTO => $existing->name, $existingPlayers),
        );

        /** @var array<string, PlayerGroup> $groups */
        $groups = [];
        /** @var array<string, array{name: string, teams: array<string, true>}> $unclear */
        $unclear = [];
        /** @var array<string, GuessedOrderDTO> $guessed */
        $guessed = [];

        foreach ($mentions as $index => $mention) {
            $clean = $cleaned[$index];
            $mapping = $mappingOf[$index];

            if ($mapping !== null && $mapping->playerId !== null) {
                $existing = $existingById[$mapping->playerId];
                $key = 'id:' . $existing->id;
                $groups[$key] ??= new PlayerGroup($key, $existing->id);
                // A name given together with the player id is the corrected spelling of the database player.
                $groups[$key]->add($mapping->name ?? $existing->name, $clean->name, $mention->teamName, $clean->ratingId, true);
                if ($mapping->name !== null) {
                    $groups[$key]->markCorrectsExisting();
                }

                continue;
            }

            $name = $mapping?->name;
            if ($name === null) {
                $order = $orders[$clean->name];
                if ($order->name === null) {
                    $unclearKey = $this->normalizer->nameKey($clean->name);
                    $unclear[$unclearKey] ??= ['name' => $clean->name, 'teams' => []];
                    if ($mention->teamName !== null) {
                        $unclear[$unclearKey]['teams'][$mention->teamName] = true;
                    }

                    continue;
                }

                if ($order->confidence === NameOrderConfidence::Guessed && $mapping === null) {
                    $guessed[$clean->name] = new GuessedOrderDTO($clean->name, $order->name);
                }
                $name = $order->name;
            }

            $key = 'name:' . $this->nameKeyOf($name);
            if ($mapping?->name?->patronymic !== null) {
                // The owner named the patronymic: namesakes with different patronymics are different people.
                $key .= '|' . $this->normalizer->nameKey($mapping->name->patronymic);
            }
            $groups[$key] ??= new PlayerGroup($key, null);
            $groups[$key]->add($name, $clean->name, $mention->teamName, $clean->ratingId, $mapping !== null);
        }

        $decisions = [];
        foreach ($unclear as $item) {
            $decisions[] = new PlayerDecisionDTO(
                PlayerDecisionReason::OrderUnclear,
                $item['name'],
                [$item['name']],
                array_keys($item['teams']),
                [],
            );
        }

        $this->mergeNamesakes($groups, $decisions);
        $this->matchExisting($groups, $existingPlayers, $decisions);
        $this->findPatronymicConflicts($groups, $decisions);
        $this->findNearSourceNames($groups, $decisions);

        $players = array_map(static fn(PlayerGroup $group) => $group->toResolvedPlayer(), array_values($groups));
        usort(
            $players,
            static fn($first, $second): int => [mb_strtolower($first->name->lastName), mb_strtolower($first->name->firstName)]
                <=> [mb_strtolower($second->name->lastName), mb_strtolower($second->name->firstName)],
        );

        usort(
            $decisions,
            static fn(PlayerDecisionDTO $first, PlayerDecisionDTO $second): int => [$first->reason->name, mb_strtolower($first->sourceName)]
                <=> [$second->reason->name, mb_strtolower($second->sourceName)],
        );

        $guessedOrders = array_values($guessed);
        usort(
            $guessedOrders,
            static fn(GuessedOrderDTO $first, GuessedOrderDTO $second): int => mb_strtolower($first->sourceName)
                <=> mb_strtolower($second->sourceName),
        );

        return new PlayerResolutionDTO($players, $decisions, $guessedOrders, count($mentions));
    }

    /**
     * @param list<PlayerMappingDTO>        $mappings
     * @param array<int, ExistingPlayerDTO> $existingById
     *
     * @return array<string, PlayerMappingDTO>
     *
     * @throws UnexpectedValueException
     */
    private function indexMappings(array $mappings, array $existingById): array
    {
        $index = [];
        foreach ($mappings as $mapping) {
            if ($mapping->playerId !== null && !isset($existingById[$mapping->playerId])) {
                throw new UnexpectedValueException(
                    'player-mapping.csv: player ' . $mapping->playerId . ' for "' . $mapping->sourceName . '" is not in the database.',
                );
            }

            $key = $this->mappingKey($mapping->sourceName, $mapping->teamName);
            if (isset($index[$key]) && $index[$key] != $mapping) {
                throw new UnexpectedValueException(
                    'player-mapping.csv: "' . $mapping->sourceName . '" has two different decisions.',
                );
            }

            $index[$key] = $mapping;
        }

        return $index;
    }

    /**
     * @param array<string, PlayerMappingDTO> $index
     */
    private function findMapping(array $index, string $name, ?string $team): ?PlayerMappingDTO
    {
        return $index[$this->mappingKey($name, $team)] ?? $index[$this->mappingKey($name, null)] ?? null;
    }

    private function mappingKey(string $name, ?string $team): string
    {
        return $this->normalizer->nameKey($name) . '|' . ($team === null ? '' : $this->normalizer->teamKey($team));
    }

    /**
     * People with the same last and first name whose patronymic the owner has named are
     * kept apart. A mention of the same name without a patronymic joins them when there is
     * only one such person, otherwise the owner has to say which one it is.
     *
     * @param array<string, PlayerGroup> $groups
     * @param list<PlayerDecisionDTO>    $decisions
     */
    private function mergeNamesakes(array &$groups, array &$decisions): void
    {
        $plainKeys = [];
        $namedKeys = [];
        foreach (array_keys($groups) as $key) {
            if (!str_starts_with($key, 'name:')) {
                continue;
            }

            $parts = explode('|', substr($key, 5));
            $baseKey = $parts[0] . '|' . ($parts[1] ?? '');
            if (count($parts) === 3) {
                $namedKeys[$baseKey][] = $key;
            } else {
                $plainKeys[$baseKey] = $key;
            }
        }

        foreach ($namedKeys as $baseKey => $keys) {
            if (!isset($plainKeys[$baseKey])) {
                continue;
            }

            $plain = $groups[$plainKeys[$baseKey]];
            if (count($keys) === 1) {
                $groups[$keys[0]]->absorb($plain);
                unset($groups[$plainKeys[$baseKey]]);

                continue;
            }

            if (!$plain->isExplicit()) {
                $decisions[] = new PlayerDecisionDTO(
                    PlayerDecisionReason::PatronymicConflict,
                    $plain->name()->lastName . ' ' . $plain->name()->firstName,
                    $plain->spellings(),
                    $plain->teams(),
                    array_map(static fn(string $key): string => (string) $groups[$key]->name()->patronymic, $keys),
                    [$plain->name()],
                );
            }
        }
    }

    /**
     * @param array<string, PlayerGroup>   $groups
     * @param list<ExistingPlayerDTO>      $existingPlayers
     * @param list<PlayerDecisionDTO>      $decisions
     */
    private function matchExisting(array $groups, array $existingPlayers, array &$decisions): void
    {
        $existingByName = [];
        foreach ($existingPlayers as $existing) {
            $existingByName[$this->nameKeyOf($existing->name)][] = $existing;
        }

        foreach ($groups as $group) {
            if ($group->existingId() !== null) {
                continue;
            }

            $name = $group->name();
            $sameName = $existingByName[$this->nameKeyOf($name)] ?? [];
            $compatible = array_values(array_filter(
                $sameName,
                fn(ExistingPlayerDTO $existing): bool => $this->patronymicsFit($name->patronymic, $existing->name->patronymic),
            ));

            if (count($compatible) === 1) {
                $group->matchExisting($compatible[0]->id);

                continue;
            }

            if ($group->isExplicit()) {
                continue;
            }

            if ($sameName !== []) {
                $decisions[] = new PlayerDecisionDTO(
                    count($sameName) > 1 ? PlayerDecisionReason::AmbiguousExisting : PlayerDecisionReason::NearExisting,
                    $name->fullName(),
                    $group->spellings(),
                    $group->teams(),
                    array_map($this->describeExisting(...), $sameName),
                    [$name],
                    $sameName,
                );

                continue;
            }

            $near = array_values(array_filter(
                $existingPlayers,
                fn(ExistingPlayerDTO $existing): bool => $this->areNear($name, $existing->name),
            ));
            if ($near !== []) {
                $decisions[] = new PlayerDecisionDTO(
                    PlayerDecisionReason::NearExisting,
                    $name->fullName(),
                    $group->spellings(),
                    $group->teams(),
                    array_map($this->describeExisting(...), $near),
                    [$name],
                    $near,
                );
            }
        }
    }

    /**
     * @param array<string, PlayerGroup> $groups
     * @param list<PlayerDecisionDTO>    $decisions
     */
    private function findPatronymicConflicts(array $groups, array &$decisions): void
    {
        foreach ($groups as $group) {
            if ($group->isExplicit() || $group->existingId() !== null) {
                continue;
            }

            $distinct = [];
            foreach ($group->patronymics() as $patronymic) {
                $distinct[$this->normalizer->nameKey($patronymic)] = $patronymic;
            }

            if (count($distinct) > 1) {
                $decisions[] = new PlayerDecisionDTO(
                    PlayerDecisionReason::PatronymicConflict,
                    $group->name()->lastName . ' ' . $group->name()->firstName,
                    $group->spellings(),
                    $group->teams(),
                    array_values($distinct),
                    [$group->name()],
                );
            }
        }
    }

    /**
     * @param array<string, PlayerGroup> $groups
     * @param list<PlayerDecisionDTO>    $decisions
     */
    private function findNearSourceNames(array $groups, array &$decisions): void
    {
        $byLastName = [];
        $byFirstName = [];
        foreach ($groups as $group) {
            if ($group->existingId() !== null) {
                continue;
            }

            $name = $group->name();
            $byLastName[$this->normalizer->nameKey($name->lastName)][] = $group;
            $byFirstName[$this->normalizer->nameKey($name->firstName)][] = $group;
        }

        $reported = [];
        foreach ([$byLastName, $byFirstName] as $buckets) {
            foreach ($buckets as $bucket) {
                foreach ($bucket as $position => $first) {
                    foreach (array_slice($bucket, $position + 1) as $second) {
                        $pairKey = min($first->key, $second->key) . '#' . max($first->key, $second->key);
                        if (isset($reported[$pairKey]) || ($first->isExplicit() && $second->isExplicit())) {
                            continue;
                        }

                        if ($this->areNear($first->name(), $second->name())) {
                            $reported[$pairKey] = true;
                            $decisions[] = new PlayerDecisionDTO(
                                PlayerDecisionReason::NearSource,
                                $first->name()->fullName(),
                                [...$first->spellings(), ...$second->spellings()],
                                $first->teams(),
                                [$second->name()->fullName()],
                                [$first->name(), $second->name()],
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * True when two names are different but look like the same person written
     * with a typo: the same last name and similar first names, or the other way round.
     */
    private function areNear(PersonNameDTO $first, PersonNameDTO $second): bool
    {
        $firstLast = $this->normalizer->nameKey($first->lastName);
        $secondLast = $this->normalizer->nameKey($second->lastName);
        $firstFirst = $this->normalizer->nameKey($first->firstName);
        $secondFirst = $this->normalizer->nameKey($second->firstName);

        if ($firstLast === $secondLast && $firstFirst === $secondFirst) {
            return false;
        }

        if ($firstLast === $secondLast) {
            return $this->similarity->ratio($firstFirst, $secondFirst) >= self::FIRST_NAME_SIMILARITY;
        }

        if ($firstFirst === $secondFirst) {
            return $this->similarity->ratio($firstLast, $secondLast) >= self::LAST_NAME_SIMILARITY;
        }

        return false;
    }

    private function patronymicsFit(?string $first, ?string $second): bool
    {
        return $first === null
            || $second === null
            || $this->normalizer->nameKey($first) === $this->normalizer->nameKey($second);
    }

    private function nameKeyOf(PersonNameDTO $name): string
    {
        return $this->normalizer->nameKey($name->lastName) . '|' . $this->normalizer->nameKey($name->firstName);
    }

    private function describeExisting(ExistingPlayerDTO $existing): string
    {
        return $existing->name->fullName() . ' (id ' . $existing->id . ')';
    }
}
