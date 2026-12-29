<?php

declare(strict_types=1);

namespace App\Classic\Repository;

use App\Classic\Entity\Appeal;
use App\Common\Entity\Player;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentOfficial;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Enum\AppealStatus;
use App\Classic\Enum\TournamentOfficialRole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Appeal> */
class AppealRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Appeal::class);
    }

    public function findByAnswer(TournamentSessionTeamAnswer $answer): ?Appeal
    {
        return $this->findOneBy(['tournamentSessionTeamAnswer' => $answer]);
    }

    /**
     * @param list<int> $sessionTeamIds
     *
     * @return list<Appeal>
     */
    public function findBySessionTeamIds(array $sessionTeamIds): array
    {
        if ($sessionTeamIds === []) {
            return [];
        }

        return $this->createQueryBuilder('a')
            ->join('a.tournamentSessionTeamAnswer', 'ans')
            ->addSelect('ans')
            ->where('ans.tournamentSessionTeam IN (:ids)')
            ->setParameter('ids', $sessionTeamIds)
            ->orderBy('ans.tournamentSessionTeam')
            ->addOrderBy('ans.questionNumber')
            ->getQuery()
            ->getResult();
    }

    /** @param list<int> $answerIds */
    public function deleteByAnswerIds(array $answerIds): void
    {
        if ($answerIds === []) {
            return;
        }

        $this->createQueryBuilder('a')
            ->delete()
            ->where('a.tournamentSessionTeamAnswer IN (:ids)')
            ->setParameter('ids', $answerIds)
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<Appeal>
     */
    public function findByTournament(Tournament $tournament): array
    {
        return $this->createQueryBuilder('a')
            ->join('a.tournamentSessionTeamAnswer', 'ans')
            ->join('ans.tournamentSessionTeam', 'st')
            ->join('st.tournamentSession', 's')
            ->addSelect('ans', 'st')
            ->where('s.tournament = :tournament')
            ->setParameter('tournament', $tournament)
            ->orderBy('ans.questionNumber')
            ->getQuery()
            ->getResult();
    }

    public function countByTournament(Tournament $tournament): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->join('a.tournamentSessionTeamAnswer', 'ans')
            ->join('ans.tournamentSessionTeam', 'st')
            ->join('st.tournamentSession', 's')
            ->where('s.tournament = :tournament')
            ->setParameter('tournament', $tournament)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Count pending appeals across every tournament where the player is appeal jury.
     * Powers the personal menu badge for the appeal jury.
     */
    public function countPendingForJury(Player $player): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Appeal::class, 'a')
            ->join('a.tournamentSessionTeamAnswer', 'ans')
            ->join('ans.tournamentSessionTeam', 'st')
            ->join('st.tournamentSession', 's')
            ->join(TournamentOfficial::class, 'o', 'WITH', 'o.tournament = s.tournament AND o.player = :player AND o.role = :role')
            ->where('a.status = :status')
            ->setParameter('player', $player)
            ->setParameter('role', TournamentOfficialRole::AppealJury)
            ->setParameter('status', AppealStatus::Pending->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<array{tournamentId: int, tournamentName: string, total: int, resolved: int}>
     */
    public function findJuryTournamentStats(Player $player): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select(
                't.id AS tournamentId',
                't.name AS tournamentName',
                'COUNT(a.id) AS total',
                'SUM(CASE WHEN a.status IN (:resolvedStatuses) THEN 1 ELSE 0 END) AS resolved',
            )
            ->from(Appeal::class, 'a')
            ->join('a.tournamentSessionTeamAnswer', 'ans')
            ->join('ans.tournamentSessionTeam', 'st')
            ->join('st.tournamentSession', 's')
            ->join('s.tournament', 't')
            ->join(
                TournamentOfficial::class,
                'o',
                'WITH',
                'o.tournament = t AND o.player = :player AND o.role = :role',
            )
            ->setParameter('player', $player)
            ->setParameter('role', TournamentOfficialRole::AppealJury)
            ->setParameter('resolvedStatuses', [
                AppealStatus::Accepted->value,
                AppealStatus::Rejected->value,
            ])
            ->groupBy('t.id, t.name')
            ->orderBy('t.name')
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'tournamentId' => (int) $row['tournamentId'],
                'tournamentName' => $row['tournamentName'],
                'total' => (int) $row['total'],
                'resolved' => (int) $row['resolved'],
            ];
        }

        return $result;
    }
}
