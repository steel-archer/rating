<?php

declare(strict_types=1);

namespace App\Common\Repository;

use App\Common\Contract\PlayerTeamProviderInterface;
use App\Common\DTO\Request\PlayerListRequestDTO;
use App\Common\DTO\Request\PlayerSimilarityQueryDTO;
use App\Common\DTO\Response\Player\PlayerListItemDTO;
use App\Common\DTO\Response\Player\PlayerSimilarityCandidateDTO;
use App\Common\DTO\Response\Player\PlayerSnapshotDTO;
use App\Common\DTO\Response\SuggestItemDTO;
use App\Common\Entity\Player;
use App\Common\Entity\Season;
use App\Common\Entity\User;
use App\Common\Helper\LikeEscape;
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
     * Number of leading letters used to pick candidates for the similar players search.
     */
    private const int SIMILARITY_PREFIX_LENGTH = 2;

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
     * @return list<PlayerSnapshotDTO>
     */
    public function findFreeForList(PlayerListRequestDTO $requestDto): array
    {
        $rows = $this->buildFilteredQuery($requestDto)
            ->select(
                'p.id',
                "CONCAT(p.lastName, ' ', p.firstName, ' ', COALESCE(p.patronymic, '')) AS fullName",
                'p.lastName',
                'p.firstName',
                'p.patronymic',
                'town.id AS townId',
                'town.name AS townName',
                'country.id AS countryId',
                'country.name AS countryName',
                'p.updatedAt',
            )
            ->leftJoin(User::class, 'u', 'WITH', 'u.player = p')
            ->andWhere('u.id IS NULL')
            ->orderBy('p.lastName', 'ASC')
            ->addOrderBy('p.firstName', 'ASC')
            ->setFirstResult(($requestDto->page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getArrayResult();

        return $this->mapper->mapMultiple($rows, PlayerSnapshotDTO::class);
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
     * Picks players that may be the same persons as the given queries: either name of a player
     * starts with the same leading letters as either name of a query (in any order, so swapped
     * names are covered too). The caller compares names precisely afterwards.
     *
     * @param list<PlayerSimilarityQueryDTO> $queries
     * @return list<PlayerSimilarityCandidateDTO>
     */
    public function findSimilarityCandidates(array $queries): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select(sprintf(
                'NEW %s(p.id, p.lastName, p.firstName, p.patronymic, town.id, town.name, country.id, country.name, u.id, p.updatedAt)',
                PlayerSimilarityCandidateDTO::class,
            ))
            ->leftJoin('p.town', 'town')
            ->leftJoin('town.country', 'country')
            ->leftJoin('p.user', 'u');
        $conditions = $qb->expr()->orX();

        foreach ($queries as $index => $query) {
            // A typo rarely hits the first letters of both names, so a matching prefix of any name is enough.
            foreach (['lastName' => $query->lastName, 'firstName' => $query->firstName] as $field => $value) {
                if ($value === '') {
                    continue;
                }

                $conditions->add("p.lastName LIKE :$field$index OR p.firstName LIKE :$field$index");
                $qb->setParameter(
                    "$field$index",
                    LikeEscape::startsWith(mb_substr($value, 0, self::SIMILARITY_PREFIX_LENGTH)),
                );
            }
        }

        if ($conditions->count() === 0) {
            return [];
        }

        return $qb->andWhere($conditions)->getQuery()->getResult();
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
