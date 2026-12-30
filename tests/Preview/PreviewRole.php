<?php

declare(strict_types=1);

namespace App\Tests\Preview;

use Closure;

/**
 * A role in a preview scenario: who is logged in and which pages to dump.
 */
final readonly class PreviewRole
{
    /**
     * @param string $name Unique across all scenarios: it names the files and the preview role
     * @param string|null $userReference Fixture reference of the User to log in as, null for anonymous
     * @param array<string, Closure(array<string, object>): string> $pages Page name => resolver of the URL path
     */
    public function __construct(
        public string $name,
        public ?string $userReference,
        public array $pages,
    ) {
    }
}
