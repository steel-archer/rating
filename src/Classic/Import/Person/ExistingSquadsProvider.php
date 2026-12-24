<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Entity\Team;
use App\Classic\Entity\TeamPlayer;
use App\Classic\Entity\TournamentSessionTeamPlayer;
use App\Classic\Import\DTO\ExistingSquadsDTO;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the squads, the playing history and the towns of the teams that are already in the database.
 */
final readonly class ExistingSquadsProvider
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function load(string $seasonName): ExistingSquadsDTO
    {
        $squadTeamByPlayer = [];
        $teamsWithCaptain = [];
        $teamPlayers = $this->em->createQueryBuilder()
            ->select('tp', 't', 'p')
            ->from(TeamPlayer::class, 'tp')
            ->join('tp.team', 't')
            ->join('tp.player', 'p')
            ->join('tp.season', 's')
            ->where('s.name = :season')
            ->setParameter('season', $seasonName)
            ->getQuery()
            ->getResult();
        foreach ($teamPlayers as $teamPlayer) {
            /** @var TeamPlayer $teamPlayer */
            $squadTeamByPlayer[(int) $teamPlayer->getPlayer()->getId()] = $teamPlayer->getTeam()->getName();
            if ($teamPlayer->isCaptain()) {
                $teamsWithCaptain[$teamPlayer->getTeam()->getName()] = true;
            }
        }

        $history = [];
        $rows = $this->em->createQueryBuilder()
            ->select('stp', 'p', 'st', 't', 'ses', 'tr')
            ->from(TournamentSessionTeamPlayer::class, 'stp')
            ->join('stp.player', 'p')
            ->join('stp.tournamentSessionTeam', 'st')
            ->join('st.team', 't')
            ->join('st.tournamentSession', 'ses')
            ->join('ses.tournament', 'tr')
            ->join('tr.season', 's')
            ->where('s.name = :season')
            ->setParameter('season', $seasonName)
            ->getQuery()
            ->getResult();
        foreach ($rows as $row) {
            /** @var TournamentSessionTeamPlayer $row */
            $tournament = $row->getTournamentSessionTeam()->getTournamentSession()->getTournament();
            $history[(int) $row->getPlayer()->getId()][$row->getTournamentSessionTeam()->getTeam()->getName()][$tournament->getName()]
                = $tournament->getStartedAt() ?? new DateTimeImmutable();
        }

        $townByTeam = [];
        foreach ($this->em->getRepository(Team::class)->findAll() as $team) {
            $townByTeam[$team->getName()] ??= $team->getTown()->getName();
        }

        return new ExistingSquadsDTO($squadTeamByPlayer, $history, $townByTeam, $teamsWithCaptain);
    }
}
