<?php

declare(strict_types=1);

namespace App\Common\Controller\PlayerClaim;

use App\Common\Attribute\RateLimited;
use App\Common\DTO\Request\PlayerSimilarityQueryDTO;
use App\Common\Service\PlayerSimilarityFinder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Players without an account that look like the person typed in the claim form.
 */
#[Route('/player-claim/similar', name: 'player_claim_similar', methods: ['GET'])]
#[RateLimited('api_suggest')]
class SimilarController extends AbstractController
{
    public function __invoke(
        PlayerSimilarityFinder $similarityFinder,
        #[MapQueryString] PlayerSimilarityQueryDTO $query = new PlayerSimilarityQueryDTO(),
    ): Response {
        $players = $query->isSearchable()
            ? ($similarityFinder->find([0 => $query], withAccounts: false)[0] ?? [])
            : [];

        return $this->render('player_claim/_similar.html.twig', [
            'players' => $players,
            'searched' => $query->isSearchable(),
        ]);
    }
}
