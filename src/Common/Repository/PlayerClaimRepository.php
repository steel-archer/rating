<?php

declare(strict_types=1);

namespace App\Common\Repository;

use App\Common\Entity\PlayerClaim;
use App\Common\Entity\User;
use App\Common\Enum\PlayerClaimStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PlayerClaim> */
class PlayerClaimRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlayerClaim::class);
    }

    /** @return list<PlayerClaim> */
    public function findPending(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.user', 'u')
            ->leftJoin('c.player', 'p')
            ->leftJoin('p.user', 'pu')
            ->leftJoin('p.town', 'pt')
            ->leftJoin('pt.country', 'ptc')
            ->leftJoin('c.town', 't')
            ->leftJoin('t.country', 'tc')
            ->leftJoin('c.country', 'cc')
            ->addSelect('u', 'p', 'pu', 'pt', 'ptc', 't', 'tc', 'cc')
            ->andWhere('c.status = :status')
            ->setParameter('status', PlayerClaimStatus::Pending)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Number of pending claims for every player that has any.
     *
     * @return array<int, int> claim count by player id
     */
    public function countPendingByPlayer(): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('IDENTITY(c.player) AS playerId', 'COUNT(c.id) AS claims')
            ->andWhere('c.status = :status')
            ->andWhere('c.player IS NOT NULL')
            ->setParameter('status', PlayerClaimStatus::Pending)
            ->groupBy('c.player')
            ->getQuery()
            ->getArrayResult();
        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['playerId']] = (int) $row['claims'];
        }

        return $counts;
    }

    public function hasPendingClaim(User $user): bool
    {
        return $this->count(['user' => $user, 'status' => PlayerClaimStatus::Pending]) > 0;
    }

    public function countPending(): int
    {
        return $this->count(['status' => PlayerClaimStatus::Pending]);
    }

    public function rejectOtherPendingClaims(PlayerClaim $approvedClaim): void
    {
        if ($approvedClaim->getPlayer() === null) {
            return;
        }

        $this->createQueryBuilder('c')
            ->update()
            ->set('c.status', ':rejected')
            ->where('c.status = :pending')
            ->andWhere('c.id != :id')
            ->andWhere('c.player = :player')
            ->setParameter('rejected', PlayerClaimStatus::Rejected->value)
            ->setParameter('pending', PlayerClaimStatus::Pending->value)
            ->setParameter('id', $approvedClaim->getId())
            ->setParameter('player', $approvedClaim->getPlayer())
            ->getQuery()
            ->execute();
    }
}
