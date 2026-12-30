<?php

declare(strict_types=1);

namespace App\Common\Controller\Moderator\PlayerClaim;

use App\Common\Attribute\RateLimited;
use App\Common\DTO\Request\PlayerClaimApproveRequestDTO;
use App\Common\Entity\User;
use App\Common\Exception\PlayerClaimException;
use App\Common\Service\PlayerClaimService;
use Psr\Cache\InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/moderator/player-claims/{id}/approve', name: 'moderator_player_claim_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
#[RateLimited('moderator')]
class ApproveController extends AbstractController
{
    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(
        int $id,
        #[MapRequestPayload] PlayerClaimApproveRequestDTO $dto,
        PlayerClaimService $claimService,
    ): JsonResponse {
        /** @var User $moderator */
        $moderator = $this->getUser();

        try {
            $claimService->approve($id, $dto, $moderator);
        } catch (PlayerClaimException $ex) {
            return $this->json(['error' => $ex->getMessage()], 422);
        }

        return $this->json(['success' => true]);
    }
}
