<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerDecisionDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Text\ImportTextNormalizer;

/**
 * Turns an answer of the project owner into rows of player-mapping.csv. One row for
 * every written name of the question, so all spellings end up as one decided person.
 */
final readonly class PlayerAnswerBuilder
{
    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    /**
     * "These written names are the person with exactly this name".
     *
     * @return list<PlayerMappingDTO>
     */
    public function withName(PlayerDecisionDTO $decision, PersonNameDTO $name): array
    {
        return array_map(
            static fn(string $spelling): PlayerMappingDTO => new PlayerMappingDTO($spelling, null, null, $name),
            $decision->spellings,
        );
    }

    /**
     * "This is a player that is already in the database". A corrected name renames the database player.
     *
     * @return list<PlayerMappingDTO>
     */
    public function sameAsExisting(PlayerDecisionDTO $decision, ExistingPlayerDTO $existing, ?PersonNameDTO $correctedName): array
    {
        return array_map(
            static fn(string $spelling): PlayerMappingDTO => new PlayerMappingDTO($spelling, null, $existing->id, $correctedName),
            $decision->spellings,
        );
    }

    /**
     * "These are different people, keep each as it is written".
     *
     * @return list<PlayerMappingDTO>
     */
    public function differentPeople(PlayerDecisionDTO $decision): array
    {
        return array_map(
            static fn(string $spelling): PlayerMappingDTO => new PlayerMappingDTO($spelling, null, null, null),
            $decision->spellings,
        );
    }

    /**
     * The chosen name, with the patronymic taken from the other name when the chosen one has none.
     *
     * @param list<PersonNameDTO> $alternatives
     */
    public function completeWithPatronymic(PersonNameDTO $chosen, array $alternatives): PersonNameDTO
    {
        if ($chosen->patronymic !== null) {
            return $chosen;
        }

        foreach ($alternatives as $alternative) {
            if ($alternative->patronymic !== null) {
                return new PersonNameDTO($chosen->lastName, $chosen->firstName, $alternative->patronymic);
            }
        }

        return $chosen;
    }

    public function withPatronymic(PersonNameDTO $name, string $patronymic): PersonNameDTO
    {
        return new PersonNameDTO($name->lastName, $name->firstName, $patronymic);
    }

    /**
     * Two words, one of them is the last name.
     *
     * @param list<string> $words
     */
    public function bySurnameWord(array $words, int $surnameIndex): PersonNameDTO
    {
        return new PersonNameDTO($words[$surnameIndex], $words[1 - $surnameIndex], null);
    }

    /**
     * "Last name, first name, optional patronymic" written by the owner.
     */
    public function parseFullName(string $text): ?PersonNameDTO
    {
        $words = explode(' ', $this->normalizer->collapseSpaces($text));

        return match (count($words)) {
            2 => new PersonNameDTO($words[0], $words[1], null),
            3 => new PersonNameDTO($words[0], $words[1], $words[2]),
            default => null,
        };
    }
}
