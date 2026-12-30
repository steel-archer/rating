<?php

declare(strict_types=1);

namespace App\Tests\Preview;

/**
 * A set of fixtures loaded on its own (purged before loading) and the roles
 * whose pages are dumped with that data.
 *
 * Scenario fixture files bind their own users to the shared players from
 * base.yaml, so they cannot be loaded together (one user per player).
 */
final readonly class PreviewScenario
{
    /**
     * @param list<string> $fixtures Fixture files relative to tests/Fixtures/
     * @param list<PreviewRole> $roles
     */
    public function __construct(
        public array $fixtures,
        public array $roles,
    ) {
    }
}
