<?php

declare(strict_types=1);

namespace App\Classic\Import\Rating;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingPlayerMappingDTO;
use App\Classic\Import\DTO\RatingPlayerResolutionDTO;
use App\Classic\Import\DTO\ResolvedRatingPlayerDTO;
use App\Classic\Import\Text\StringSimilarity;

/**
 * Finds the database player (or the Ukrainian name of a new one) for every person of rating.chgk.info.
 * The person is the same everywhere by the rating id. A person is matched with a player we already
 * have when last name, first name and (if both have it) patronymic sound the same.
 */
final readonly class RatingPlayerResolver
{
    private const float SIMILARITY = 0.8;

    public function __construct(
        private UkrainianNameTranslator $translator,
        private StringSimilarity $similarity,
    ) {
    }

    /**
     * @param list<RatingPersonDTO>              $people
     * @param list<ExistingPlayerDTO>            $existingPlayers
     * @param array<int, RatingPlayerMappingDTO> $mappings        by rating id
     * @param array<int, list<string>>           $ratingTeams     rating id => teams (canonical names) the person played for
     * @param array<int, list<string>>           $existingTeams   database player id => teams he played or is in the squad of
     */
    public function resolve(array $people, array $existingPlayers, array $mappings, array $ratingTeams = [], array $existingTeams = []): RatingPlayerResolutionDTO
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
                $playerId = $mapping->playerId;
                if ($playerId === null && $mapping->name !== null) {
                    // "new" with an exact name: the same name that is already in the database is that player
                    // (otherwise a second run would create the person again).
                    $same = $this->candidates($person, $mapping->name, $existingPlayers);
                    $playerId = count($same) === 1 ? $same[0]->id : null;
                }
                $resolved[$person->id] = new ResolvedRatingPlayerDTO(
                    $person,
                    $playerId !== null && $mapping->name === null ? $existingById[$playerId]->name : ($mapping->name ?? $translated),
                    $playerId,
                    false,
                );
                continue;
            }

            $candidates = $this->candidates($person, $translated, $existingPlayers);
            if ($candidates === []) {
                // Spellings differ (Євген/Євгеній, Олейник/Олійник), but the person plays for the same team.
                $similar = $this->similarCandidates($translated, $existingPlayers, $ratingTeams[$person->id] ?? [], $existingTeams);
                if (count($similar) === 1) {
                    $candidates = $similar;
                    $warnings[] = $person->fullName() . ' (rating id ' . $person->id . ') is taken for '
                        . $similar[0]->name->fullName() . ' #' . $similar[0]->id . ' (similar name, same team).';
                } elseif (count($similar) > 1) {
                    $candidates = $similar;
                }
            }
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

        $resolved = $this->shareNewPlayers($resolved, $ratingTeams);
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
     * @param array<int, list<string>>            $ratingTeams
     *
     * @return array<int, ResolvedRatingPlayerDTO>
     */
    private function shareNewPlayers(array $resolved, array $ratingTeams): array
    {
        /** @var array<int, ResolvedRatingPlayerDTO> $leaders new players that other new players are merged into */
        $leaders = [];
        foreach ($resolved as $ratingId => $item) {
            if ($item->existingId !== null) {
                continue;
            }
            $leader = null;
            foreach ($leaders as $leaderId => $candidate) {
                $sameName = $this->nameKey($candidate->name) === $this->nameKey($item->name)
                    && $this->translator->skeleton($candidate->name->patronymic ?? '') === $this->translator->skeleton($item->name->patronymic ?? '');
                $sameTeam = array_intersect($ratingTeams[$leaderId] ?? [], $ratingTeams[$ratingId] ?? []) !== [];
                if ($sameName || ($sameTeam && $this->similarity($candidate->name, $item->name) !== null)) {
                    $leader = $leaderId;
                    break;
                }
            }
            if ($leader === null) {
                $leaders[$ratingId] = $item;
                continue;
            }
            $resolved[$ratingId] = new ResolvedRatingPlayerDTO($item->person, $leaders[$leader]->name, null, $item->guessed, $leader);
        }

        return $resolved;
    }

    /**
     * Players of the database whose name sounds like the name of the person and who play for one of his teams.
     *
     * @param list<ExistingPlayerDTO>  $existingPlayers
     * @param list<string>             $teams
     * @param array<int, list<string>> $existingTeams
     *
     * @return list<ExistingPlayerDTO> the best fitting players (several only when they fit equally)
     */
    private function similarCandidates(PersonNameDTO $name, array $existingPlayers, array $teams, array $existingTeams): array
    {
        if ($teams === []) {
            return [];
        }
        $best = [];
        $bestScore = 0.0;
        foreach ($existingPlayers as $existing) {
            if (array_intersect($teams, $existingTeams[$existing->id] ?? []) === []) {
                continue;
            }
            $score = $this->similarity($name, $existing->name);
            if ($score === null || $score < $bestScore) {
                continue;
            }
            if ($score > $bestScore) {
                $best = [];
                $bestScore = $score;
            }
            $best[] = $existing;
        }

        return $best;
    }

    /**
     * @return float|null null when the names are too different to be one person
     */
    private function similarity(PersonNameDTO $first, PersonNameDTO $second): ?float
    {
        $last = $this->ratio($first->lastName, $second->lastName);
        $firstName = $this->ratio($first->firstName, $second->firstName);
        if ($last < self::SIMILARITY || $firstName < self::SIMILARITY) {
            return null;
        }
        if (
            $first->patronymic !== null
            && $second->patronymic !== null
            && $this->ratio($first->patronymic, $second->patronymic) < self::SIMILARITY
        ) {
            return null;
        }

        return $last + $firstName;
    }

    private function ratio(string $first, string $second): float
    {
        return $this->similarity->ratio($this->translator->skeleton($first), $this->translator->skeleton($second));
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
