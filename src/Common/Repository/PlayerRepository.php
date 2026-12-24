<?php

declare(strict_types=1);

namespace App\Common\Repository;

use App\Common\Contract\PlayerTeamProviderInterface;
use App\Common\DTO\Request\PlayerListRequestDTO;
use App\Common\DTO\Response\Player\FreePlayerListItemDTO;
use App\Common\DTO\Response\Player\PlayerListItemDTO;
use App\Common\DTO\Response\SuggestItemDTO;
use App\Common\Entity\Player;
use App\Common\Entity\PlayerClaim;
use App\Common\Entity\Season;
use App\Common\Entity\User;
use App\Common\Helper\LikeEscape;
use App\Common\Helper\NameSimilarity;
use App\Common\Mapping\Mapper;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Player> */
class PlayerRepository extends ServiceEntityRepository
{
    private const int PER_PAGE = 50;

    /**
     * Number of leading letters used to pick candidates for the duplicate search.
     */
    private const int DUPLICATE_PREFIX_LENGTH = 2;

    public function __construct(
        ManagerRegistry $registry,
        private Mapper $mapper,
        private PlayerTeamProviderInterface $playerTeamProvider,
    ) {
        parent::__construct($registry, Player::class);
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findWithTown(int $id): ?Player
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.town', 't')
            ->leftJoin('t.country', 'c')
            ->leftJoin('p.user', 'u')
            ->addSelect('t', 'c', 'u')
            ->where('p.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<PlayerListItemDTO>
     */
    public function findForList(PlayerListRequestDTO $requestDto, ?Season $currentSeason = null): array
    {
        $qb = $this->buildFilteredQuery($requestDto)
            ->select(
                'p.id',
                "CONCAT(p.lastName, ' ', p.firstName, ' ', COALESCE(p.patronymic, '')) AS fullName",
                'town.name AS townName',
                'country.name AS countryName',
                'CASE WHEN u.id IS NOT NULL THEN true ELSE false END AS hasUser',
            )
            ->leftJoin(User::class, 'u', 'WITH', 'u.player = p')
            ->orderBy('p.lastName', 'ASC')
            ->addOrderBy('p.firstName', 'ASC')
            ->setFirstResult(($requestDto->page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE);

        $rows = $qb->getQuery()->getArrayResult();

        if ($currentSeason !== null && $rows !== []) {
            $playerIds = array_column($rows, 'id');
            $teams = $this->playerTeamProvider->getTeamsByPlayerIds($playerIds, $currentSeason);

            $rows = array_map(static function (array $row) use ($teams): array {
                $team = $teams[$row['id']] ?? null;
                $row['teamId'] = $team['teamId'] ?? null;
                $row['teamName'] = $team['teamName'] ?? null;

                return $row;
            }, $rows);
        } else {
            $rows = array_map(static function (array $row): array {
                $row['teamId'] = null;
                $row['teamName'] = null;

                return $row;
            }, $rows);
        }

        return $this->mapper->mapMultiple($rows, PlayerListItemDTO::class);
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function getLastPageNumber(PlayerListRequestDTO $requestDto): int
    {
        $total = (int) $this->buildFilteredQuery($requestDto)
            ->select('COUNT(p.id)')
            ->getQuery()
            ->getSingleScalarResult();

        return max(1, (int) ceil($total / self::PER_PAGE));
    }

    /**
     * @return list<FreePlayerListItemDTO>
     */
    public function findFreeForList(PlayerListRequestDTO $requestDto): array
    {
        $rows = $this->buildFilteredQuery($requestDto)
            ->select(
                'p.id',
                "CONCAT(p.lastName, ' ', p.firstName, ' ', COALESCE(p.patronymic, '')) AS fullName",
                'town.name AS townName',
            )
            ->leftJoin(User::class, 'u', 'WITH', 'u.player = p')
            ->andWhere('u.id IS NULL')
            ->orderBy('p.lastName', 'ASC')
            ->addOrderBy('p.firstName', 'ASC')
            ->setFirstResult(($requestDto->page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getArrayResult();

        return $this->mapper->mapMultiple($rows, FreePlayerListItemDTO::class);
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function getFreeLastPageNumber(PlayerListRequestDTO $requestDto): int
    {
        $total = (int) $this->buildFilteredQuery($requestDto)
            ->select('COUNT(p.id)')
            ->leftJoin(User::class, 'u', 'WITH', 'u.player = p')
            ->andWhere('u.id IS NULL')
            ->getQuery()
            ->getSingleScalarResult();

        return max(1, (int) ceil($total / self::PER_PAGE));
    }

    /**
     * Finds players without an account whose last and first names are the same as in the
     * "new player" claims or differ by a typo, so a moderator can link a claim instead of
     * creating a duplicate. The closest matches come first.
     *
     * @param list<PlayerClaim> $claims
     * @return array<int, list<Player>> players grouped by claim id
     */
    public function findFreeDuplicatesForClaims(array $claims): array
    {
        $newClaims = array_values(array_filter($claims, static fn(PlayerClaim $claim): bool => $claim->isNew()));

        if ($newClaims === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->select('p.id', 'p.lastName', 'p.firstName')
            ->leftJoin('p.user', 'u')
            ->andWhere('u.id IS NULL');

        $conditions = $qb->expr()->orX();

        foreach ($newClaims as $index => $claim) {
            // A typo rarely hits the first letters of both names, so either prefix is enough to become a candidate.
            $conditions->add("p.lastName LIKE :lastName$index");
            $qb->setParameter("lastName$index", LikeEscape::startsWith(mb_substr($claim->getLastName(), 0, self::DUPLICATE_PREFIX_LENGTH)));

            if ($claim->getFirstName() !== null && $claim->getFirstName() !== '') {
                $conditions->add("p.firstName LIKE :firstName$index");
                $qb->setParameter("firstName$index", LikeEscape::startsWith(mb_substr($claim->getFirstName(), 0, self::DUPLICATE_PREFIX_LENGTH)));
            }
        }

        $candidates = $qb->andWhere($conditions)->getQuery()->getArrayResult();

        /** @var array<int, array<int, int>> $distancesByClaim claim id => player id => total distance */
        $distancesByClaim = [];

        foreach ($newClaims as $claim) {
            foreach ($candidates as $candidate) {
                if (
                    !NameSimilarity::isSimilar($claim->getLastName(), $candidate['lastName'])
                    || !NameSimilarity::isSimilar($claim->getFirstName() ?? '', $candidate['firstName'])
                ) {
                    continue;
                }

                $distancesByClaim[(int) $claim->getId()][$candidate['id']] =
                    NameSimilarity::distance($claim->getLastName(), $candidate['lastName'])
                    + NameSimilarity::distance($claim->getFirstName() ?? '', $candidate['firstName']);
            }
        }

        if ($distancesByClaim === []) {
            return [];
        }

        $playerIds = array_values(array_unique(array_merge(...array_map('array_keys', $distancesByClaim))));

        /** @var list<Player> $players */
        $players = $this->createQueryBuilder('p')
            ->leftJoin('p.town', 'town')
            ->addSelect('town')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $playerIds)
            ->getQuery()
            ->getResult();

        $playersById = [];

        foreach ($players as $player) {
            $playersById[$player->getId()] = $player;
        }

        $result = [];

        foreach ($distancesByClaim as $claimId => $distances) {
            asort($distances);

            foreach (array_keys($distances) as $playerId) {
                $result[$claimId][] = $playersById[$playerId];
            }
        }

        return $result;
    }

    /**
     * @return list<SuggestItemDTO>
     */
    public function suggest(string $query): array
    {
        $rows = $this->createQueryBuilder('p')
            ->leftJoin('p.town', 'town')
            ->leftJoin('town.country', 'country')
            ->select(
                'p.id',
                "CONCAT(p.lastName, ' ', p.firstName, ' ', COALESCE(p.patronymic, '')) AS name",
                'town.name AS townName',
                'country.name AS countryName',
            )
            ->where("CONCAT(p.lastName, ' ', p.firstName, ' ', COALESCE(p.patronymic, '')) LIKE :q")
            ->setParameter('q', LikeEscape::contains($query))
            ->setMaxResults(10)
            ->orderBy('p.lastName')
            ->getQuery()
            ->getArrayResult();

        $rows = array_map(static fn(array $row) => [
            'id' => $row['id'],
            'name' => trim($row['name']),
            'townName' => $row['townName'],
            'countryName' => $row['countryName'],
        ], $rows);

        return $this->mapper->mapMultiple($rows, SuggestItemDTO::class);
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findUserByPlayerId(int $playerId): ?User
    {
        $player = $this->createQueryBuilder('p')
            ->join('p.user', 'u')
            ->addSelect('u')
            ->where('p.id = :id')
            ->setParameter('id', $playerId)
            ->getQuery()
            ->getOneOrNullResult();

        return $player?->getUser();
    }

    /**
     * @param list<int> $ids
     * @return list<Player>
     */
    public function findByIdsWithUser(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->leftJoin('p.user', 'u')
            ->addSelect('u')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('p.lastName', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private function buildFilteredQuery(PlayerListRequestDTO $requestDto): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.town', 'town')
            ->leftJoin('town.country', 'country');

        if ($requestDto->lastName !== null && $requestDto->lastName !== '') {
            $qb->andWhere('p.lastName LIKE :lastName')
                ->setParameter('lastName', LikeEscape::contains($requestDto->lastName));
        }

        if ($requestDto->firstName !== null && $requestDto->firstName !== '') {
            $qb->andWhere('p.firstName LIKE :firstName')
                ->setParameter('firstName', LikeEscape::contains($requestDto->firstName));
        }

        if ($requestDto->patronymic !== null && $requestDto->patronymic !== '') {
            $qb->andWhere('p.patronymic LIKE :patronymic')
                ->setParameter('patronymic', LikeEscape::contains($requestDto->patronymic));
        }

        if ($requestDto->townId !== null) {
            $qb->andWhere('town.id = :townId')
                ->setParameter('townId', $requestDto->townId);
        }

        if ($requestDto->countryId !== null) {
            $qb->andWhere('country.id = :countryId')
                ->setParameter('countryId', $requestDto->countryId);
        }

        return $qb;
    }
}
