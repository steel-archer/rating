<?php

declare(strict_types=1);

namespace App\Common\Repository;

use App\Common\Entity\PlayerChange;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PlayerChange> */
class PlayerChangeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlayerChange::class);
    }
}
