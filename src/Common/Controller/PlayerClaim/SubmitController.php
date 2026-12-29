<?php

declare(strict_types=1);

namespace App\Common\Controller\PlayerClaim;

use App\Common\Attribute\RateLimited;
use App\Common\DTO\Request\PlayerClaimRequestDTO;
use App\Common\Entity\User;
use App\Common\Exception\PlayerClaimException;
use App\Common\Service\PlayerClaimService;
use App\Common\Service\UserContactsService;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/player-claim', name: 'player_claim_submit', methods: ['POST'])]
#[RateLimited('claim')]
class SubmitController extends AbstractController
{
    public function __invoke(
        #[MapRequestPayload] PlayerClaimRequestDTO $dto,
        PlayerClaimService $service,
        UserContactsService $contactsService,
    ): JsonResponse {
        /** @var User $user */
        $user = $this->getUser();

        $contactsService->updateFromDto($user, $dto);
        $user->setTermsAcceptedAt(new DateTimeImmutable());

        try {
            $service->submit($dto, $user);
        } catch (PlayerClaimException $ex) {
            $code = $ex->getMessage() === 'common.not_found' ? 404 : 422;

            return $this->json(['error' => $ex->getMessage()], $code);
        }

        return $this->json(['success' => true], 201);
    }
}
