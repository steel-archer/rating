<?php

declare(strict_types=1);

namespace App\Common\Repository;

use App\Common\DTO\Request\VenueListRequestDTO;
use App\Common\DTO\Response\Venue\VenueListItemDTO;
use App\Common\Entity\Player;
use App\Common\Entity\Venue;
use App\Common\Entity\VenueRepresentative;
use App\Common\Helper\LikeEscape;
use App\Common\Mapping\Mapper;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Venue> */
class VenueRepository extends ServiceEntityRepository
{
    private const int PER_PAGE = 50;

    public function __construct(ManagerRegistry $registry, private Mapper $mapper)
    {
        parent::__construct($registry, Venue::class);
    }

    /**
     * @return list<int>
     */
    public function findApprovedIds(): array
    {
        return $this->createQueryBuilder('v')
            ->select('v.id')
            ->where('v.isApproved = true')
            ->orderBy('v.id')
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findWithTown(int $id): ?Venue
    {
        return $this->createQueryBuilder('v')
            ->join('v.town', 'town')
            ->join('town.country', 'country')
            ->addSelect('town', 'country')
            ->where('v.id = :id')
            ->andWhere('v.isApproved = true')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<VenueListItemDTO>
     */
    public function findForList(VenueListRequestDTO $requestDto): array
    {
        $rows = $this->buildFilteredQuery($requestDto)
            ->select('v.id', 'v.name', 'town.name AS townName', 'country.name AS countryName')
            ->orderBy('v.name', 'ASC')
            ->setFirstResult(($requestDto->page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getArrayResult();

        return $this->mapper->mapMultiple($rows, VenueListItemDTO::class);
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function getLastPageNumber(VenueListRequestDTO $requestDto): int
    {
        $total = (int) $this->buildFilteredQuery($requestDto)
            ->select('COUNT(DISTINCT v.id)')
            ->getQuery()
            ->getSingleScalarResult();

        return max(1, (int) ceil($total / self::PER_PAGE));
    }

    /**
     * Venues the player can manage: those they created plus those where they
     * are a representative (without duplicates).
     *
     * @return list<Venue>
     */
    public function findManageableByPlayer(Player $player): array
    {
        return $this->createQueryBuilder('v')
            ->join('v.town', 'town')
            ->addSelect('town')
            ->leftJoin(VenueRepresentative::class, 'vr', 'WITH', 'vr.venue = v AND vr.player = :player')
            ->where('v.createdBy = :player')
            ->orWhere('vr.id IS NOT NULL')
            ->setParameter('player', $player)
            ->orderBy('v.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Venue>
     */
    public function findPendingApproval(): array
    {
        return $this->createQueryBuilder('v')
            ->join('v.town', 'town')
            ->leftJoin('v.createdBy', 'creator')
            ->addSelect('town', 'creator')
            ->where('v.isApproved = false')
            ->orderBy('v.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countPendingApproval(): int
    {
        return (int) $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->where('v.isApproved = false')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function existsByNameAndTown(string $name, int $townId): bool
    {
        return (bool) $this->createQueryBuilder('v')
            ->select('1')
            ->where('v.name = :name')
            ->andWhere('v.town = :townId')
            ->setParameter('name', $name)
            ->setParameter('townId', $townId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function buildFilteredQuery(VenueListRequestDTO $requestDto): QueryBuilder
    {
        $qb = $this->createQueryBuilder('v')
            ->join('v.town', 'town')
            ->join('town.country', 'country')
            ->andWhere('v.isApproved = true');

        if ($requestDto->name !== null && $requestDto->name !== '') {
            $qb->andWhere('v.name LIKE :name')
                ->setParameter('name', LikeEscape::contains($requestDto->name));
        }

        if ($requestDto->mode === VenueListRequestDTO::MODE_ONLINE) {
            // Online venues live in the dedicated "Online" town, which is excluded
            // from the town autocomplete, so town/country filters do not apply here.
            $qb->andWhere('v.isOnline = true');
        } else {
            if ($requestDto->mode === VenueListRequestDTO::MODE_OFFLINE) {
                $qb->andWhere('v.isOnline = false');
            }

            if ($requestDto->townId !== null) {
                $qb->andWhere('town.id = :townId')
                    ->setParameter('townId', $requestDto->townId);
            }

            if ($requestDto->countryId !== null) {
                $qb->andWhere('country.id = :countryId')
                    ->setParameter('countryId', $requestDto->countryId);
            }
        }

        if ($requestDto->representative !== null && $requestDto->representative !== '') {
            $qb->join(VenueRepresentative::class, 'vr', 'WITH', 'vr.venue = v')
                ->join('vr.player', 'rep')
                ->andWhere("CONCAT(rep.lastName, ' ', rep.firstName, ' ', COALESCE(rep.patronymic, '')) LIKE :rep")
                ->setParameter('rep', LikeEscape::contains($requestDto->representative));
        }

        return $qb;
    }
}
