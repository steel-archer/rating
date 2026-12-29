<?php

declare(strict_types=1);

namespace App\Classic\Controller\My\SessionClaim;

use App\Common\Attribute\RateLimited;
use App\Classic\DTO\Request\Session\AddDateRequestDTO;
use App\Classic\Entity\TournamentSession;
use App\Common\Entity\User;
use App\Classic\Security\SessionRepresentativeVoter;
use App\Classic\Service\SessionClaimService;
use DateMalformedStringException;
use LogicException;
use Psr\Cache\InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/my/session-claims/{id}/date', name: 'my_session_claim_add_date', requirements: ['id' => '\d+'], methods: ['POST'])]
#[RateLimited('mutation')]
class AddDateController extends AbstractController
{
    /**
     * @throws DateMalformedStringException
     * @throws InvalidArgumentException
     */
    public function __invoke(
        TournamentSession $session,
        #[MapRequestPayload] AddDateRequestDTO $dto,
        SessionClaimService $service,
    ): JsonResponse {
        $this->denyAccessUnlessGranted(SessionRepresentativeVoter::MANAGE, $session);

        /** @var User $user */
        $user = $this->getUser();

        try {
            $service->addDate($session, $user->getPlayer(), $dto);
        } catch (LogicException $ex) {
            return $this->json(['error' => $ex->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }
}
