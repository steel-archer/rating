<?php

declare(strict_types=1);

namespace App\Classic\DTO\Response\Sitemap;

final readonly class SitemapUrlDTO
{
    public function __construct(
        public string $location,
    ) {
    }
}
