<?php

declare(strict_types=1);

namespace App\Classic\Controller\Sitemap;

use App\Classic\Service\SitemapService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/sitemap.xml', name: 'sitemap', methods: ['GET'])]
class IndexController extends AbstractController
{
    public function __invoke(SitemapService $sitemapService): Response
    {
        $response = $this->render('sitemap/index.xml.twig', [
            'urls' => $sitemapService->getUrls(),
        ]);
        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');

        return $response;
    }
}
