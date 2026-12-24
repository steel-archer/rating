<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\NameOrderDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\Enum\NameOrderConfidence;

/**
 * Tells the last name from the first name in written names: "Прізвище Ім'я",
 * "Ім'я Прізвище", with or without a patronymic.
 *
 * A name with a patronymic is clear by the patronymic ending. Two-word names
 * are decided by the names already known for sure (from clear names and from the
 * players that are already in the database), repeated until nothing new is
 * learned. What is left is guessed by typical surname endings, and what cannot be
 * guessed stays unresolved.
 */
final readonly class NameOrderResolver
{
    private const string PATRONYMIC_ENDING = '/(ович|евич|євич|йович|івна|ївна|овна|евна|євна|ієвна|ична|ічна|ич)$/u';

    /**
     * Endings of first names are deliberately left out ("-іна" is in "Альбіна", "-ий" is in "Дмитрий").
     */
    private const string SURNAME_ENDING = '/(енко|ко|ук|юк|чук|ський|цький|ська|цька|ова|єва|ева|ов|єв|ев|ін|ич|ець|ак|як|ик)$/u';

    /**
     * @param list<string>        $names        names without annotations
     * @param list<PersonNameDTO> $knownPeople  people that are known for sure (for example from the database)
     *
     * @return array<string, NameOrderDTO> by the name as passed in
     */
    public function resolve(array $names, array $knownPeople): array
    {
        $firstNames = [];
        $lastNames = [];
        foreach ($knownPeople as $person) {
            $firstNames[mb_strtolower($person->firstName)] = true;
            $lastNames[mb_strtolower($person->lastName)] = true;
        }

        $results = [];
        $twoWordNames = [];
        foreach (array_unique($names) as $name) {
            $words = explode(' ', $name);
            if (count($words) === 3) {
                $results[$name] = $this->resolveThreeWords($words);
                $this->learn($results[$name], $firstNames, $lastNames);
            } elseif (count($words) === 2) {
                $twoWordNames[$name] = $words;
            } else {
                $results[$name] = new NameOrderDTO(null, NameOrderConfidence::Unresolved);
            }
        }

        do {
            $learned = false;
            foreach ($twoWordNames as $name => $words) {
                $order = $this->orderByKnownNames($words, $firstNames, $lastNames);
                if ($order === null) {
                    continue;
                }

                $results[$name] = new NameOrderDTO($order, NameOrderConfidence::Certain);
                unset($twoWordNames[$name]);
                $this->learn($results[$name], $firstNames, $lastNames);
                $learned = true;
            }
        } while ($learned);

        foreach ($twoWordNames as $name => $words) {
            $results[$name] = $this->guessByEndings($words);
        }

        return $results;
    }

    /**
     * @param list<string> $words
     */
    private function resolveThreeWords(array $words): NameOrderDTO
    {
        [$first, $second, $third] = $words;
        $firstIsPatronymic = $this->isPatronymic($first);
        $secondIsPatronymic = $this->isPatronymic($second);
        $thirdIsPatronymic = $this->isPatronymic($third);

        if ($thirdIsPatronymic && !$secondIsPatronymic) {
            return new NameOrderDTO(new PersonNameDTO($first, $second, $third), NameOrderConfidence::Certain);
        }

        if ($secondIsPatronymic && !$firstIsPatronymic && !$thirdIsPatronymic) {
            return new NameOrderDTO(new PersonNameDTO($third, $first, $second), NameOrderConfidence::Certain);
        }

        return new NameOrderDTO(null, NameOrderConfidence::Unresolved);
    }

    /**
     * @param list<string>        $words
     * @param array<string, true> $firstNames
     * @param array<string, true> $lastNames
     */
    private function orderByKnownNames(array $words, array $firstNames, array $lastNames): ?PersonNameDTO
    {
        [$first, $second] = $words;
        $lowerFirst = mb_strtolower($first);
        $lowerSecond = mb_strtolower($second);

        $lastNameFirst = (isset($firstNames[$lowerSecond]) ? 1 : 0) + (isset($lastNames[$lowerFirst]) ? 1 : 0);
        $firstNameFirst = (isset($firstNames[$lowerFirst]) ? 1 : 0) + (isset($lastNames[$lowerSecond]) ? 1 : 0);

        if ($lastNameFirst > $firstNameFirst) {
            return new PersonNameDTO($first, $second, null);
        }

        if ($firstNameFirst > $lastNameFirst) {
            return new PersonNameDTO($second, $first, null);
        }

        return null;
    }

    /**
     * @param list<string> $words
     */
    private function guessByEndings(array $words): NameOrderDTO
    {
        [$first, $second] = $words;
        $firstLooksLikeSurname = preg_match(self::SURNAME_ENDING, mb_strtolower($first)) === 1;
        $secondLooksLikeSurname = preg_match(self::SURNAME_ENDING, mb_strtolower($second)) === 1;

        if ($firstLooksLikeSurname && !$secondLooksLikeSurname) {
            return new NameOrderDTO(new PersonNameDTO($first, $second, null), NameOrderConfidence::Guessed);
        }

        if ($secondLooksLikeSurname && !$firstLooksLikeSurname) {
            return new NameOrderDTO(new PersonNameDTO($second, $first, null), NameOrderConfidence::Guessed);
        }

        return new NameOrderDTO(null, NameOrderConfidence::Unresolved);
    }

    private function isPatronymic(string $word): bool
    {
        return preg_match(self::PATRONYMIC_ENDING, mb_strtolower($word)) === 1;
    }

    /**
     * @param array<string, true> $firstNames
     * @param array<string, true> $lastNames
     */
    private function learn(NameOrderDTO $order, array &$firstNames, array &$lastNames): void
    {
        if ($order->name === null || $order->confidence !== NameOrderConfidence::Certain) {
            return;
        }

        $firstNames[mb_strtolower($order->name->firstName)] = true;
        $lastNames[mb_strtolower($order->name->lastName)] = true;
    }
}
