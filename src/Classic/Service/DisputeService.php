<?php

declare(strict_types=1);

namespace App\Classic\Service;

use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Enum\DisputeStatus;
use App\Classic\Enum\TournamentFormat;
use App\Classic\Repository\TournamentSessionTeamAnswerRepository;
use App\Classic\Repository\TournamentSessionTeamRepository;
use App\Classic\Service\Cache\CacheInvalidator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Cache\InvalidArgumentException;

class DisputeService
{
    public function __construct(
        private TournamentSessionTeamAnswerRepository $answerRepository,
        private TournamentSessionTeamRepository $sessionTeamRepository,
        private EntityManagerInterface $em,
        private CacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function createDispute(
        TournamentSession $session,
        int $sessionTeamId,
        int $questionNumber,
        string $text,
    ): void {
        if ($session->getTournament()->getFormat() === TournamentFormat::Centralized) {
            throw new LogicException('dispute.error.centralized_not_allowed');
        }

        $sessionTeam = $this->sessionTeamRepository->find($sessionTeamId);
        if ($sessionTeam === null || $sessionTeam->getTournamentSession()->getId() !== $session->getId()) {
            throw new LogicException('common.not_found');
        }

        $existingAnswer = $this->answerRepository->findOneBy([
            'tournamentSessionTeam' => $sessionTeam,
            'questionNumber' => $questionNumber,
        ]);

        if ($existingAnswer === null) {
            throw new LogicException('common.not_found');
        }

        if ($existingAnswer->getDisputeStatus() !== null) {
            throw new LogicException('dispute.error.already_exists');
        }

        if ($existingAnswer->isCorrect()) {
            throw new LogicException('dispute.error.already_correct');
        }

        $existingAnswer->setDisputeText($text);
        $existingAnswer->setDisputeStatus(DisputeStatus::Created);

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament($session->getTournament());
    }

    /**
     * @param list<int> $answerIds
     *
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function submitDisputes(TournamentSession $session, array $answerIds): void
    {
        if ($session->getTournament()->getFormat() === TournamentFormat::Centralized) {
            throw new LogicException('dispute.error.centralized_not_allowed');
        }

        $disputes = $this->answerRepository->findDisputesBySessionAndIds($session, $answerIds);

        if ($disputes === []) {
            throw new LogicException('dispute.error.nothing_to_submit');
        }

        foreach ($disputes as $dispute) {
            if ($dispute->getDisputeStatus() !== DisputeStatus::Created) {
                throw new LogicException('dispute.error.invalid_status');
            }
            $dispute->setDisputeStatus(DisputeStatus::Submitted);
        }

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament($session->getTournament());
    }

    /**
     * @throws LogicException
     */
    public function deleteDispute(TournamentSessionTeamAnswer $answer): void
    {
        if ($answer->getDisputeStatus() !== DisputeStatus::Created) {
            throw new LogicException('dispute.error.cannot_delete');
        }

        $answer->setDisputeText(null);
        $answer->setDisputeStatus(null);
        $answer->setDisputeComment(null);

        $this->em->flush();
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function acceptDispute(TournamentSessionTeamAnswer $answer, ?string $comment): void
    {
        $tournament = $answer->getTournamentSessionTeam()->getTournamentSession()->getTournament();

        $this->em->wrapInTransaction(function () use ($answer, $comment, $tournament): void {
            // Another jury member may be removing the question right now.
            $this->em->refresh($tournament, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($answer);

            if ($answer->getDisputeStatus() !== DisputeStatus::Submitted) {
                throw new LogicException('dispute.error.already_resolved');
            }

            $answer->setDisputeStatus(DisputeStatus::Accepted);
            $answer->setDisputeComment($comment);
            // A removed question gives no point, whatever the jury decides about the answer to it.
            $answer->setIsCorrect(!$answer->isQuestionRemoved());
            $answer->getTournamentSessionTeam()->recalculateScore();
        });

        $this->cacheInvalidator->invalidateTournamentWithParticipants($tournament);
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function rejectDispute(TournamentSessionTeamAnswer $answer, ?string $comment): void
    {
        if ($answer->getDisputeStatus() !== DisputeStatus::Submitted) {
            throw new LogicException('dispute.error.already_resolved');
        }

        $answer->setDisputeStatus(DisputeStatus::Rejected);
        $answer->setDisputeComment($comment);

        $this->em->flush();
        $this->cacheInvalidator->invalidateTournament(
            $answer->getTournamentSessionTeam()->getTournamentSession()->getTournament(),
        );
    }
}
