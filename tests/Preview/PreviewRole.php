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
     * @param array<string, array<string, Closure(array<string, object>): string>> $frames Page name =>
     *     Turbo Frame id => resolver of the fragment URL. The fragment is rendered under the same role and
     *     put into the page in place of its empty frame, for frames that JS fills after a user action.
     * @param array<string, Closure(array<string, object>): string> $requestedFrames Turbo Frame id =>
     *     resolver of a fragment URL that the page's JS requests by itself; the URL must match the one
     *     the JS builds, so the preview can serve the fragment to the frame.
     */
    public function __construct(
        public string $name,
        public ?string $userReference,
        public array $pages,
        public array $frames = [],
        public array $requestedFrames = [],
    ) {
    }
}
