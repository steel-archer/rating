<?php

declare(strict_types=1);

namespace App\Tests\Preview;

use App\Tests\FixturesTrait;
use Closure;
use JsonException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Not a regular test: renders pages with fixture data under different roles
 * and saves the HTML to var/preview/ so that tools/preview can open it in a
 * real browser (see docs/PREVIEW.md). Excluded from the default suite; run it
 * through ./bin/preview.sh or ./bin/test.sh tests/Preview.
 */
final class PreviewDumpTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @throws JsonException
     */
    public function testDumpPages(): void
    {
        $client = static::createClient();
        $outputDir = dirname(__DIR__, 2) . '/var/preview';
        $this->resetOutputDir($outputDir);

        $manifest = [];
        $roleNames = [];
        foreach ($this->scenarios() as $scenario) {
            // Entities of the previous scenario are purged from the database.
            static::getContainer()->get('doctrine')->getManager()->clear();
            $objects = self::loadFixtures($scenario->fixtures);
            foreach ($scenario->roles as $role) {
                self::assertArrayNotHasKey($role->name, $roleNames, 'Preview role names must be unique');
                $roleNames[$role->name] = true;
                $this->dumpRole($client, $outputDir, $manifest, $role, $objects);
            }
        }

        file_put_contents(
            $outputDir . '/manifest.json',
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        self::assertNotEmpty($manifest);
    }

    /**
     * Scenarios with their roles and pages.
     * Add pages here when a new screen needs a visual check.
     *
     * @return list<PreviewScenario>
     */
    private function scenarios(): array
    {
        return [
            new PreviewScenario(
                [
                    'Entity/base.yaml',
                    'Entity/users.yaml',
                    'Entity/tournaments_detailed.yaml',
                    'Entity/my_tournaments.yaml',
                    'Entity/player_claims_proposal.yaml',
                    'Entity/tournament_moderation.yaml',
                ],
                [
                    new PreviewRole('anonymous', null, [
                        'home' => static fn(): string => '/',
                        'tournaments' => static fn(): string => '/tournaments',
                        'teams' => static fn(): string => '/teams',
                        'venues' => static fn(): string => '/venues',
                        'license' => static fn(): string => '/license',
                        'tournament' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId(),
                        'team' => static fn(array $o): string => '/team/' . $o['team_alpha']->getId(),
                        'venue' => static fn(array $o): string => '/venue/' . $o['venue_kyiv']->getId(),
                    ]),
                    new PreviewRole('player', 'user_with_player', [
                        'home' => static fn(): string => '/',
                        'players' => static fn(): string => '/players',
                        'player' => static fn(array $o): string => '/player/' . $o['player_shevchenko']->getId(),
                        'tournament' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId(),
                        'tournament_detailed' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId() . '/detailed',
                        'tournament_sessions' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId() . '/sessions',
                        'session' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId()
                            . '/sessions/' . $o['session_detailed']->getId(),
                        'my_team' => static fn(): string => '/my/team',
                    ]),
                    new PreviewRole('creator', 'user_creator', [
                        'my_tournaments' => static fn(): string => '/my/tournaments',
                        'my_tournament_new' => static fn(): string => '/my/tournaments/new',
                        'my_tournament_edit' => static fn(array $o): string => '/my/tournaments/' . $o['tournament_draft']->getId() . '/edit',
                        'my_venues' => static fn(): string => '/my/venues',
                    ]),
                    new PreviewRole('moderator', 'user_moderator', [
                        'moderator_player_claims' => static fn(): string => '/moderator/player-claims',
                        'moderator_tournaments' => static fn(): string => '/moderator/tournaments',
                    ]),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_venues.yaml'],
                [
                    new PreviewRole('venue_moderator', 'user_moderator', [
                        'moderator_venues' => static fn(): string => '/moderator/venues',
                    ]),
                ],
            ),
            new PreviewScenario(
                [
                    'Entity/base.yaml',
                    'Entity/tournaments.yaml',
                    'Entity/users.yaml',
                    'Entity/player_claims_similarity.yaml',
                    'Entity/preview_claimant.yaml',
                ],
                [
                    /**
                     * The user's name prefills the form, so its JS asks for similar players
                     * (the same URL as player-claim-form.js builds). The manual search shows
                     * results only after a submit, so that frame is put into the second dump;
                     * the query parameter only tells the two dumps of the same page apart.
                     */
                    new PreviewRole(
                        'claimant',
                        'user_preview_claimant',
                        [
                            'player_claim' => static fn(): string => '/player-claim',
                            'player_claim_search' => static fn(): string => '/player-claim?preview=search',
                        ],
                        [
                            'player_claim_search' => [
                                'claim-search' => static fn(): string => '/player-claim/search?'
                                    . http_build_query(['lastName' => 'Фран']),
                            ],
                        ],
                        [
                            'claim-similar' => static fn(): string => '/player-claim/similar?'
                                . http_build_query(['lastName' => 'Адамс', 'firstName' => 'Тетяна']),
                        ],
                    ),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/captain_claims.yaml'],
                [
                    new PreviewRole('cc_moderator', 'user_cc_moderator', [
                        'moderator_captain_claims' => static fn(): string => '/moderator/captain-claims',
                    ]),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/team_management.yaml'],
                [
                    new PreviewRole('captain', 'user_captain', [
                        'my_team' => static fn(): string => '/my/team',
                    ]),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/session_claims.yaml'],
                [
                    new PreviewRole('representative', 'user_representative', [
                        'my_session_claims' => static fn(): string => '/my/session-claims',
                        'my_session_claim_edit' => static fn(array $o): string => '/my/session-claims/' . $o['session_approved']->getId() . '/edit',
                        'my_session_claim_squad' => static fn(array $o): string => '/my/session-claims/' . $o['session_approved']->getId() . '/squad',
                        'my_hosted_sessions' => static fn(): string => '/my/hosted-sessions',
                    ]),
                    new PreviewRole('organizer', 'user_organizer', [
                        'my_tournament_claims' => static fn(): string => '/my/tournament-claims',
                        'tournament_sessions' => static fn(array $o): string => '/tournament/' . $o['tournament_session_test']->getId() . '/sessions',
                    ]),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/disputes.yaml'],
                [
                    new PreviewRole('dispute_rep', 'user_dispute_rep', [
                        'my_session_claim_disputes' => static fn(array $o): string => '/my/session-claims/' . $o['session_dispute']->getId() . '/disputes',
                        'tournament_disputes' => static fn(array $o): string => '/tournament/' . $o['tournament_dispute']->getId() . '/disputes',
                    ]),
                    new PreviewRole('dispute_jury', 'user_dispute_jury', [
                        'my_disputes' => static fn(): string => '/my/disputes',
                        'my_disputes_tournament' => static fn(array $o): string => '/my/disputes/' . $o['tournament_dispute']->getId(),
                    ]),
                ],
            ),
            new PreviewScenario(
                ['Entity/base.yaml', 'Entity/appeals.yaml'],
                [
                    new PreviewRole('appeal_player', 'user_appeal_player', [
                        'tournament_appeals' => static fn(array $o): string => '/tournament/' . $o['tournament_appeal']->getId() . '/appeals',
                        'tournament_appeal_create' => static fn(array $o): string => '/tournament/' . $o['tournament_appeal']->getId() . '/appeals/create',
                    ]),
                    new PreviewRole('appeal_jury', 'user_appeal_jury', [
                        'my_appeals' => static fn(): string => '/my/appeals',
                        'my_appeals_tournament' => static fn(array $o): string => '/my/appeals/' . $o['tournament_appeal']->getId(),
                    ]),
                ],
            ),
        ];
    }

    /**
     * Dumps the pages of a role and the lazy Turbo Frames found on them.
     *
     * @param KernelBrowser $client HTTP client
     * @param string $outputDir Directory for the HTML files
     * @param list<array<string, int|string|null>> $manifest Manifest to append the entries to
     * @param PreviewRole $role Role to log in as
     * @param array<string, object> $objects Loaded fixtures
     */
    private function dumpRole(
        KernelBrowser $client,
        string $outputDir,
        array &$manifest,
        PreviewRole $role,
        array $objects,
    ): void {
        $client->getCookieJar()->clear();
        if ($role->userReference !== null) {
            $client->loginUser($objects[$role->userReference]);
        }
        $fragments = [];
        foreach ($role->pages as $name => $pathResolver) {
            $injected = array_map(static fn(Closure $resolver): string => $resolver($objects), $role->frames[$name] ?? []);
            $html = $this->dump($client, $outputDir, $manifest, $role->name, $name, $pathResolver($objects), null, $injected);
            foreach ($this->frameSources($html) as $frameId => $framePath) {
                $fragments[$framePath] ??= $frameId;
            }
        }
        // Lazy Turbo Frames are fetched under the same role, so the preview
        // does not have to ask the dev server (no session, different DB).
        foreach ($role->requestedFrames as $frameId => $pathResolver) {
            $fragments[$pathResolver($objects)] ??= $frameId;
        }
        foreach ($fragments as $framePath => $frameId) {
            $name = 'frame_' . trim((string) preg_replace('/[^a-z0-9]+/i', '_', $framePath), '_');
            $this->dump($client, $outputDir, $manifest, $role->name, $name, $framePath, $frameId);
        }
    }

    /**
     * Requests a path and saves the response body and a manifest entry.
     *
     * @param KernelBrowser $client HTTP client
     * @param string $outputDir Directory for the HTML files
     * @param list<array<string, int|string|null>> $manifest Manifest to append the entry to
     * @param string $role Role the client is logged in as
     * @param string $name Page name used in the file name
     * @param string $path URL path with query string
     * @param string|null $frameId Turbo Frame id when the path is a frame fragment
     * @param array<string, string> $injectedFrames Frame id => fragment path to put into the page
     *
     * @return string Response body
     */
    private function dump(
        KernelBrowser $client,
        string $outputDir,
        array &$manifest,
        string $role,
        string $name,
        string $path,
        ?string $frameId,
        array $injectedFrames = [],
    ): string {
        $server = $frameId === null ? [] : ['HTTP_TURBO_FRAME' => $frameId];
        $client->request('GET', $path, [], [], $server);
        $response = $client->getResponse();
        $status = $response->getStatusCode();
        $html = (string) $response->getContent();
        foreach ($injectedFrames as $injectedId => $fragmentPath) {
            $client->request('GET', $fragmentPath, [], [], ['HTTP_TURBO_FRAME' => $injectedId]);
            self::assertResponseIsSuccessful(sprintf('Fragment %s for %s', $fragmentPath, $path));
            $html = $this->injectFrame($html, $injectedId, (string) $client->getResponse()->getContent());
        }
        $file = sprintf('%s__%s.html', $role, $name);
        file_put_contents($outputDir . '/' . $file, $html);
        $manifest[] = [
            'role' => $role,
            'name' => $name,
            'path' => $path,
            'status' => $status,
            'file' => $file,
            'frame' => $frameId,
        ];

        return $html;
    }

    /**
     * Replaces the frame with the given id in the page by the same frame from a
     * fragment response and opens the <details> that wraps it, if any.
     *
     * @param string $pageHtml Page HTML with an empty (or initial) frame
     * @param string $frameId Turbo Frame id
     * @param string $fragmentHtml Fragment response that contains the frame
     *
     * @return string Page HTML with the fragment in place
     */
    private function injectFrame(string $pageHtml, string $frameId, string $fragmentHtml): string
    {
        // The frames of the preview pages are not nested, so the first closing tag ends the frame.
        $pattern = '/<turbo-frame\b[^>]*\bid="' . preg_quote($frameId, '/') . '"[^>]*>.*?<\/turbo-frame>/s';
        self::assertSame(1, preg_match($pattern, $fragmentHtml, $fragment), 'Frame ' . $frameId . ' in the fragment');
        self::assertSame(
            1,
            preg_match($pattern, $pageHtml, $match, PREG_OFFSET_CAPTURE),
            'Frame ' . $frameId . ' in the page',
        );
        $offset = $match[0][1];
        $html = substr_replace($pageHtml, $fragment[0], $offset, strlen($match[0][0]));

        $before = substr($html, 0, $offset);
        $detailsStart = strrpos($before, '<details');
        $detailsEnd = strrpos($before, '</details>');
        if ($detailsStart !== false && ($detailsEnd === false || $detailsEnd < $detailsStart)) {
            $html = substr_replace($html, '<details open', $detailsStart, strlen('<details'));
        }

        return $html;
    }

    /**
     * Finds lazy Turbo Frames (`<turbo-frame id="..." src="...">`) with local sources.
     *
     * @param string $html Page HTML
     *
     * @return array<string, string> Frame id => decoded local path
     */
    private function frameSources(string $html): array
    {
        preg_match_all('/<turbo-frame\b[^>]*>/i', $html, $tags);
        $sources = [];
        foreach ($tags[0] as $tag) {
            if (
                preg_match('/\bid="([^"]+)"/', $tag, $id) === 1
                && preg_match('/\bsrc="(\/[^"\/][^"]*)"/', $tag, $src) === 1
            ) {
                $sources[$id[1]] = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5);
            }
        }

        return $sources;
    }

    private function resetOutputDir(string $outputDir): void
    {
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o775, true);
        }
        foreach (glob($outputDir . '/*.html') ?: [] as $file) {
            unlink($file);
        }
    }
}
