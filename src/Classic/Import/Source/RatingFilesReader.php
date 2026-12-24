<?php

declare(strict_types=1);

namespace App\Classic\Import\Source;

use App\Classic\Import\DTO\RatingMemberDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingTeamResultDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Reads <id>.tournament.json and <id>.results.json downloaded by app:import:fetch-rating.
 */
final readonly class RatingFilesReader
{
    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function read(string $directory, int $ratingId): RatingTournamentDTO
    {
        $tournament = $this->readJson($directory . '/' . $ratingId . '.tournament.json');
        $results = $this->readJson($directory . '/' . $ratingId . '.results.json');

        $quantities = $tournament['questionQty'] ?? null;
        if (!is_array($quantities) || $quantities === []) {
            throw new UnexpectedValueException($ratingId . ': "questionQty" is missing.');
        }
        ksort($quantities, SORT_NUMERIC);

        $teams = [];
        foreach ($results as $row) {
            if (!is_array($row) || !is_array($row['team'] ?? null) || !is_string($row['mask'] ?? null)) {
                throw new UnexpectedValueException($ratingId . ': unexpected result row.');
            }
            $members = [];
            foreach ($row['teamMembers'] ?? [] as $member) {
                $members[] = new RatingMemberDTO($this->readPerson($member['player'] ?? null), (bool) ($member['captain'] ?? false));
            }
            $teams[] = new RatingTeamResultDTO(
                (int) ($row['team']['id'] ?? 0),
                (string) ($row['team']['name'] ?? ''),
                (string) ($row['team']['town']['name'] ?? ''),
                $row['mask'],
                $members,
            );
        }

        return new RatingTournamentDTO(
            $ratingId,
            array_values(array_map(intval(...), $quantities)),
            is_numeric($tournament['trueDL'] ?? null) ? (float) $tournament['trueDL'] : null,
            $this->readPeople($tournament['orgcommittee'] ?? []),
            $this->readPeople($tournament['editors'] ?? []),
            $this->readPeople($tournament['gameJury'] ?? []),
            $this->readPeople($tournament['appealJury'] ?? []),
            $teams,
        );
    }

    /**
     * @return list<RatingPersonDTO>
     *
     * @throws UnexpectedValueException
     */
    private function readPeople(mixed $nodes): array
    {
        $people = [];
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $people[] = $this->readPerson($node);
        }

        return $people;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function readPerson(mixed $node): RatingPersonDTO
    {
        if (!is_array($node) || !is_int($node['id'] ?? null) || !is_string($node['surname'] ?? null) || !is_string($node['name'] ?? null)) {
            throw new UnexpectedValueException('A person without id, surname or name.');
        }
        $patronymic = is_string($node['patronymic'] ?? null) && trim($node['patronymic']) !== '' ? trim($node['patronymic']) : null;

        return new RatingPersonDTO($node['id'], trim($node['surname']), trim($node['name']), $patronymic);
    }

    /**
     * @return array<mixed>
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path . ' (run app:import:fetch-rating).');
        }
        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $ex) {
            throw new UnexpectedValueException($path . ': ' . $ex->getMessage());
        }
        if (!is_array($data)) {
            throw new UnexpectedValueException($path . ': an object or a list was expected.');
        }

        return $data;
    }
}
