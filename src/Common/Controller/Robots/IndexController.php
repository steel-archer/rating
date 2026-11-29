<?php

declare(strict_types=1);

namespace App\Common\Controller\Robots;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Served dynamically (not as a static file) because the Sitemap directive needs an absolute URL.
 * Closed sections are listed so crawlers do not waste requests on pages that redirect to the login.
 */
#[Route('/robots.txt', name: 'robots', methods: ['GET'])]
class IndexController extends AbstractController
{
    private const array DISALLOWED_PATHS = [
        '/player',
        '/my/',
        '/moderator',
        '/connect/',
        '/api/',
        '/logout',
        '/tournament/documents/',
        '/tournament/*/appeals/create',
    ];

    public function __invoke(): Response
    {
        $lines = ['User-agent: *'];
        foreach (self::DISALLOWED_PATHS as $path) {
            $lines[] = 'Disallow: ' . $path;
        }
        $lines[] = '';
        $lines[] = 'Sitemap: ' . $this->generateUrl('sitemap', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new Response(implode("\n", $lines) . "\n", Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
