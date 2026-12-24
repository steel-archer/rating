<?php

declare(strict_types=1);

namespace App\Classic\Import\Rating;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingPlayerMappingDTO;
use App\Classic\Import\DTO\RatingPlayerResolutionDTO;
use App\Classic\Import\DTO\ResolvedRatingPlayerDTO;

/**
 * Finds the database player (or the Ukrainian name of a new one) for every person of rating.chgk.info.
 * The person is the same everywhere by the rating id. A person is matched with a player we already
 * have when last name, first name and (if both have it) patronymic sound the same.
 */
final readonly class RatingPlayerResolver
{
    public function __construct(private UkrainianNameTranslator $translator)
    {
    }

    /**
     * @param list<RatingPersonDTO>             $people
     * @param list<ExistingPlayerDTO>           $existingPlayers
     * @param array<int, RatingPlayerMappingDTO> $mappings by rating id
     */
    public function resolve(array $people, array $existingPlayers, array $mappings): RatingPlayerResolutionDTO
    {
        $existingById = [];
        foreach ($existingPlayers as $existing) {
            $existingById[$existing->id] = $existing;
        }

        $patronymics = $this->patronymicsByName($people);

        $problems = [];
        $warnings = [];
        $resolved = [];
        foreach ($people as $person) {
            if (isset($resolved[$person->id])) {
                continue;
            }
            $translated = $this->translate($person);
            if ($translated->patronymic === null) {
                // The same name with a patronymic elsewhere on the website: the website has the person twice.
                $known = $patronymics[$this->nameKey($translated)] ?? [];
                if (count($known) === 1) {
                    $translated = new PersonNameDTO($translated->lastName, $translated->firstName, reset($known));
                }
            }
            $mapping = $mappings[$person->id] ?? null;
            if ($mapping !== null) {
                if ($mapping->playerId !== null && !isset($existingById[$mapping->playerId])) {
                    $problems[] = 'rating-player-mapping.csv: player ' . $mapping->playerId . ' for rating id '
                        . $person->id . ' is not in the database.';
                    continue;
                }
                $resolved[$person->id] = new ResolvedRatingPlayerDTO(
                    $person,
                    $mapping->name ?? ($mapping->playerId !== null ? $existingById[$mapping->playerId]->name : $translated),
                    $mapping->playerId,
                    false,
                );
                continue;
            }

            $candidates = $this->candidates($person, $translated, $existingPlayers);
            if (count($candidates) > 1) {
                $problems[] = $person->fullName() . ' (rating id ' . $person->id . '): several players of the database fit ('
                    . implode(', ', array_map(
                        static fn(ExistingPlayerDTO $candidate): string => $candidate->name->fullName() . ' #' . $candidate->id,
                        $candidates,
                    )) . '), choose one in rating-player-mapping.csv.';
                continue;
            }
            $resolved[$person->id] = $candidates === []
                ? new ResolvedRatingPlayerDTO($person, $translated, null, true)
                : new ResolvedRatingPlayerDTO($person, $candidates[0]->name, $candidates[0]->id, false);
        }

        $resolved = $this->shareNewPlayers($resolved);
        $warnings = [...$warnings, ...$this->findDoubles($resolved)];

        return new RatingPlayerResolutionDTO($resolved, $problems, $warnings);
    }

    /**
     * @param list<RatingPersonDTO> $people
     *
     * @return array<string, array<string, string>> last and first name key => skeleton of the patronymic => the patronymic
     */
    private function patronymicsByName(array $people): array
    {
        $result = [];
        foreach ($people as $person) {
            $name = $this->translate($person);
            if ($name->patronymic !== null) {
                $result[$this->nameKey($name)][$this->translator->skeleton($name->patronymic)] = $name->patronymic;
            }
        }

        return $result;
    }

    private function nameKey(PersonNameDTO $name): string
    {
        return $this->translator->skeleton($name->lastName) . '|' . $this->translator->skeleton($name->firstName);
    }

    public function translate(RatingPersonDTO $person): PersonNameDTO
    {
        return new PersonNameDTO(
            $this->translator->surname($person->surname),
            $this->translator->firstName($person->name),
            $person->patronymic === null ? null : $this->translator->patronymic($person->patronymic),
        );
    }

    /**
     * @param list<ExistingPlayerDTO> $existingPlayers
     *
     * @return list<ExistingPlayerDTO> the best fitting players: the ones with the same patronymic when there are such
     */
    private function candidates(RatingPersonDTO $person, PersonNameDTO $translated, array $existingPlayers): array
    {
        $surnameKeys = [
            $this->translator->skeleton($translated->lastName),
            $this->translator->skeleton($person->surname),
        ];
        $firstNameKey = $this->translator->skeleton($translated->firstName);
        $patronymicKey = $translated->patronymic === null ? null : $this->translator->skeleton($translated->patronymic);

        $fits = [];
        $exact = [];
        foreach ($existingPlayers as $existing) {
            if (
                !in_array($this->translator->skeleton($existing->name->lastName), $surnameKeys, true)
                || $this->translator->skeleton($existing->name->firstName) !== $firstNameKey
            ) {
                continue;
            }
            $existingPatronymic = $existing->name->patronymic === null ? null : $this->translator->skeleton($existing->name->patronymic);
            if ($patronymicKey !== null && $existingPatronymic !== null) {
                if ($patronymicKey === $existingPatronymic) {
                    $exact[] = $existing;
                    $fits[] = $existing;
                }
                continue;
            }
            $fits[] = $existing;
        }

        return $exact !== [] ? $exact : $fits;
    }

    /**
     * Several people of the website with the same new name are one new player (the website has a person twice).
     *
     * @param array<int, ResolvedRatingPlayerDTO> $resolved
     *
     * @return array<int, ResolvedRatingPlayerDTO>
     */
    private function shareNewPlayers(array $resolved): array
    {
        $first = [];
        foreach ($resolved as $ratingId => $item) {
            if ($item->existingId !== null) {
                continue;
            }
            $key = $this->nameKey($item->name) . '|' . $this->translator->skeleton($item->name->patronymic ?? '');
            $first[$key] ??= $ratingId;
            if ($first[$key] !== $ratingId) {
                $resolved[$ratingId] = new ResolvedRatingPlayerDTO($item->person, $item->name, null, $item->guessed, $first[$key]);
            }
        }

        return $resolved;
    }

    /**
     * @param array<int, ResolvedRatingPlayerDTO> $resolved
     *
     * @return list<string>
     */
    private function findDoubles(array $resolved): array
    {
        $byTarget = [];
        foreach ($resolved as $item) {
            $key = $item->existingId !== null ? 'id:' . $item->existingId : 'name:' . mb_strtolower($item->name->fullName());
            $byTarget[$key][] = $item;
        }
        $warnings = [];
        foreach ($byTarget as $items) {
            if (count($items) > 1) {
                $warnings[] = $items[0]->name->fullName() . ' is the same person for rating ids '
                    . implode(', ', array_map(static fn(ResolvedRatingPlayerDTO $item): int => $item->person->id, $items)) . '.';
            }
        }

        return $warnings;
    }
}
