<?php

declare(strict_types=1);

namespace App\Common\Service;

use App\Common\DTO\Request\PlayerSimilarityQueryDTO;
use App\Common\DTO\Response\Moderator\SimilarClaimDTO;
use App\Common\DTO\Response\Player\PlayerSimilarityCandidateDTO;
use App\Common\DTO\Response\Player\PlayerSnapshotDTO;
use App\Common\Entity\PlayerClaim;
use App\Common\Helper\NameSimilarity;
use App\Common\Mapping\Mapper;
use App\Common\Repository\PlayerRepository;

/**
 * Finds existing players (and pending claims) that probably describe the same person.
 *
 * Last and first names are compared with a typo tolerance, in both orders, because users
 * often type them swapped. Patronymic and town never exclude a player, they only rank matches.
 */
class PlayerSimilarityFinder
{
    private const int DEFAULT_LIMIT = 5;

    /**
     * Extra edits charged for a match where last and first names are swapped.
     */
    private const int SWAPPED_PENALTY = 1;

    private const int DISTANCE_WEIGHT = 1000;

    private const int PATRONYMIC_WEIGHT = 100;

    private const int TOWN_WEIGHT = 10;

    /**
     * Both values are present and equal (or similar).
     */
    private const int RANK_MATCH = 0;

    /**
     * One of the values is missing, nothing to compare.
     */
    private const int RANK_UNKNOWN = 1;

    /**
     * Both values are present and differ.
     */
    private const int RANK_MISMATCH = 2;

    public function __construct(
        private PlayerRepository $playerRepository,
        private Mapper $mapper,
    ) {
    }

    /**
     * Players similar to the "new player" claims (claims linked to a player are skipped).
     *
     * @param list<PlayerClaim> $claims
     * @return array<int, list<PlayerSnapshotDTO>> similar players by claim id, claims without matches are omitted
     */
    public function findForClaims(array $claims, int $limit = self::DEFAULT_LIMIT): array
    {
        $queries = [];

        foreach ($claims as $claim) {
            if ($claim->isNew()) {
                /** @var PlayerSimilarityQueryDTO $query */
                $query = $this->mapper->map($claim, PlayerSimilarityQueryDTO::class);
                $queries[(int) $claim->getId()] = $query;
            }
        }

        return $this->find($queries, $limit);
    }

    /**
     * Players similar to every query, the closest first. Players that already have an account
     * are included (flagged by `hasUser`) so a moderator can spot a second account of one person.
     *
     * @param array<int, PlayerSimilarityQueryDTO> $queries queries keyed by a caller identifier
     * @param int $limit maximum number of players per query
     * @param bool $withAccounts false leaves only the players that can be claimed (without an account)
     * @return array<int, list<PlayerSnapshotDTO>> similar players by the query key, keys without matches are omitted
     */
    public function find(array $queries, int $limit = self::DEFAULT_LIMIT, bool $withAccounts = true): array
    {
        if ($queries === []) {
            return [];
        }

        $candidates = $this->playerRepository->findSimilarityCandidates(array_values($queries));
        $result = [];

        foreach ($queries as $key => $query) {
            $scored = [];

            foreach ($candidates as $candidate) {
                if (!$withAccounts && $candidate->hasUser) {
                    continue;
                }

                $score = $this->score($query, $candidate);

                if ($score !== null) {
                    $scored[] = [$score, $candidate];
                }
            }

            if ($scored === []) {
                continue;
            }

            usort(
                $scored,
                static fn(array $left, array $right): int => [$left[0], $left[1]->id] <=> [$right[0], $right[1]->id],
            );

            $result[$key] = array_map(
                static fn(array $item): PlayerSnapshotDTO => new PlayerSnapshotDTO(
                    id: $item[1]->id,
                    fullName: implode(
                        ' ',
                        array_filter([$item[1]->lastName, $item[1]->firstName, $item[1]->patronymic]),
                    ),
                    lastName: $item[1]->lastName,
                    firstName: $item[1]->firstName,
                    patronymic: $item[1]->patronymic,
                    townId: $item[1]->townId,
                    townName: $item[1]->townName,
                    countryId: $item[1]->countryId,
                    countryName: $item[1]->countryName,
                    hasUser: $item[1]->hasUser,
                    version: $item[1]->updatedAt->getTimestamp(),
                ),
                array_slice($scored, 0, $limit),
            );
        }

        return $result;
    }

    /**
     * Other pending "new player" claims that describe the same person, so a moderator
     * does not create two players for one human.
     *
     * @param list<PlayerClaim> $claims
     * @return array<int, list<SimilarClaimDTO>> similar claims by claim id, claims without matches are omitted
     */
    public function findSimilarClaims(array $claims): array
    {
        $newClaims = array_values(array_filter($claims, static fn(PlayerClaim $claim): bool => $claim->isNew()));
        $result = [];

        foreach ($newClaims as $claim) {
            foreach ($newClaims as $other) {
                if ($claim === $other) {
                    continue;
                }

                $distance = $this->namesDistance(
                    $claim->getLastName(),
                    $claim->getFirstName() ?? '',
                    $other->getLastName(),
                    $other->getFirstName() ?? '',
                );

                if ($distance !== null) {
                    $result[(int) $claim->getId()][] = new SimilarClaimDTO(
                        id: (int) $other->getId(),
                        userEmail: $other->getUser()->getEmail(),
                        fullName: implode(
                            ' ',
                            array_filter([$other->getLastName(), $other->getFirstName(), $other->getPatronymic()]),
                        ),
                    );
                }
            }
        }

        return $result;
    }

    /**
     * Lower is closer. Null means the candidate is not similar at all.
     */
    private function score(PlayerSimilarityQueryDTO $query, PlayerSimilarityCandidateDTO $candidate): ?int
    {
        $distance = $this->namesDistance(
            $query->lastName,
            $query->firstName,
            $candidate->lastName,
            $candidate->firstName,
        );

        if ($distance === null) {
            return null;
        }

        return $distance * self::DISTANCE_WEIGHT
            + $this->patronymicRank($query->patronymic, $candidate->patronymic) * self::PATRONYMIC_WEIGHT
            + $this->townRank($query->townName, $candidate->townName) * self::TOWN_WEIGHT
            // Between equally close players the one without an account goes first, it is the one that can be linked.
            + ($candidate->hasUser ? 1 : 0);
    }

    /**
     * Total number of edits between two "last name + first name" pairs, either as typed or swapped.
     * Null when the pairs are not similar.
     */
    private function namesDistance(
        string $lastName,
        string $firstName,
        string $otherLastName,
        string $otherFirstName,
    ): ?int {
        $distances = [];

        if (
            NameSimilarity::isSimilar($lastName, $otherLastName)
            && NameSimilarity::isSimilar($firstName, $otherFirstName)
        ) {
            $distances[] = NameSimilarity::distance($lastName, $otherLastName)
                + NameSimilarity::distance($firstName, $otherFirstName);
        }

        if (
            NameSimilarity::isSimilar($lastName, $otherFirstName)
            && NameSimilarity::isSimilar($firstName, $otherLastName)
        ) {
            $distances[] = NameSimilarity::distance($lastName, $otherFirstName)
                + NameSimilarity::distance($firstName, $otherLastName)
                + self::SWAPPED_PENALTY;
        }

        return $distances === [] ? null : min($distances);
    }

    private function patronymicRank(?string $first, ?string $second): int
    {
        if ($first === null || $first === '' || $second === null || $second === '') {
            return self::RANK_UNKNOWN;
        }

        return NameSimilarity::isSimilar($first, $second) ? self::RANK_MATCH : self::RANK_MISMATCH;
    }

    private function townRank(?string $first, ?string $second): int
    {
        if ($first === null || $first === '' || $second === null || $second === '') {
            return self::RANK_UNKNOWN;
        }

        return mb_strtolower($first) === mb_strtolower($second) ? self::RANK_MATCH : self::RANK_MISMATCH;
    }
}
