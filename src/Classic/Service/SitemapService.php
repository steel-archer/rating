<?php

declare(strict_types=1);

namespace App\Classic\Service;

use App\Classic\DTO\Response\Sitemap\SitemapUrlDTO;
use App\Classic\Repository\TeamRepository;
use App\Classic\Repository\TournamentRepository;
use App\Common\Repository\VenueRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds the list of public URLs for sitemap.xml: only pages that anonymous visitors can open.
 * Player pages are intentionally absent, they require a login.
 */
class SitemapService
{
    public function __construct(
        private readonly TournamentRepository $tournamentRepository,
        private readonly TeamRepository $teamRepository,
        private readonly VenueRepository $venueRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return list<SitemapUrlDTO>
     */
    public function getUrls(): array
    {
        $urls = [];
        foreach (['home', 'tournament_index', 'team_index', 'venue_index'] as $route) {
            $urls[] = $this->url($route);
        }
        foreach ($this->tournamentRepository->findPublishedIds() as $id) {
            $urls[] = $this->url('tournament_show', $id);
        }
        foreach ($this->teamRepository->findAllIds() as $id) {
            $urls[] = $this->url('team_show', $id);
        }
        foreach ($this->venueRepository->findApprovedIds() as $id) {
            $urls[] = $this->url('venue_show', $id);
        }

        return $urls;
    }

    private function url(string $route, ?int $id = null): SitemapUrlDTO
    {
        $parameters = $id === null ? [] : ['id' => $id];

        return new SitemapUrlDTO(
            location: $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }
}
