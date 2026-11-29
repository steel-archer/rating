<?php

declare(strict_types=1);

namespace App\Classic\Controller\Tournament;

use App\Classic\DTO\Response\My\TournamentDocumentDTO;
use App\Classic\DTO\Response\Tournament\ModerationClaimDTO;
use App\Classic\Enum\TournamentDocumentVisibility;
use App\Classic\Repository\TournamentDocumentRepository;
use App\Common\Entity\User;
use App\Common\Exception\EntityNotFoundException;
use App\Common\Mapping\Mapper;
use App\Classic\Repository\TournamentModerationClaimRepository;
use App\Classic\Repository\TournamentSessionRepository;
use App\Classic\Service\TournamentAccessService;
use App\Classic\Service\TournamentService;
use App\Common\Repository\VenueRepresentativeRepository;
use Psr\Cache\InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/tournament/{id}', name: 'tournament_show', requirements: ['id' => '\d+'], methods: ['GET'])]
class ShowController extends AbstractController
{
    /**
     * @throws EntityNotFoundException
     * @throws InvalidArgumentException
     * @throws NotFoundHttpException
     */
    public function __invoke(
        int $id,
        TournamentService $tournamentService,
        TournamentModerationClaimRepository $claimRepository,
        TournamentAccessService $accessService,
        VenueRepresentativeRepository $representativeRepository,
        TournamentSessionRepository $sessionRepository,
        TournamentDocumentRepository $documentRepository,
        Mapper $mapper,
    ): Response {
        $tournament = $tournamentService->get($id);
        $tournamentEntity = $tournamentService->getEntity($id);

        /** @var User|null $user */
        $user = $this->getUser();
        $player = $user?->getPlayer();

        // Unpublished tournaments are only visible to organizers (creator and co-organizers) and moderators
        if (!$accessService->isVisible($tournamentEntity, $player, $this->isGranted('ROLE_MODERATOR'))) {
            throw $this->createNotFoundException();
        }

        $claim = $this->isGranted('ROLE_MODERATOR')
            ? $claimRepository->findByTournamentId($id)
            : null;

        $canViewDisputes = $accessService->canViewDisputes($tournamentEntity, $player);

        // A player may register to host a session only while registration is open,
        // and they represent at least one approved venue.
        $registrationOpen = $tournamentEntity->isRegistrationOpen();
        $hasApprovedVenue = $player !== null && $representativeRepository->hasVenuesByPlayer($player);
        $canSubmitClaim = $registrationOpen && $hasApprovedVenue;

        /**
         * Shortcut to the player's own sessions of this tournament. Only a venue
         * representative can have any, so skip the query for everyone else.
         */
        $manageableSessionIds = $hasApprovedVenue
            ? $sessionRepository->findManageableIdsByTournamentAndPlayer($tournamentEntity, $player)
            : [];
        $manageableSessionCount = count($manageableSessionIds);

        return $this->render('tournament/show.html.twig', [
            'tournament' => $tournament,
            'moderationClaim' => $claim !== null ? $mapper->map($claim, ModerationClaimDTO::class) : null,
            'canViewDisputes' => $canViewDisputes,
            'canViewAppeals' => $canViewDisputes,
            'canSubmitClaim' => $canSubmitClaim,
            // Prompt the player to get an approved venue when that is the only thing missing.
            'needsApprovedVenue' => $registrationOpen && $player !== null && !$hasApprovedVenue,
            'manageableSessionCount' => $manageableSessionCount,
            // Set only when there is exactly one, to link straight to it.
            'manageableSessionId' => $manageableSessionCount === 1 ? $manageableSessionIds[0] : null,
            'openDocuments' => $mapper->mapMultiple(
                $documentRepository->findByTournament($tournamentEntity, TournamentDocumentVisibility::Open),
                TournamentDocumentDTO::class,
            ),
        ]);
    }
}
