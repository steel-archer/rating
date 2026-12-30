<?php

declare(strict_types=1);

namespace App\Tests\Preview;

use App\Tests\FixturesTrait;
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

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/users.yaml',
        'Entity/tournaments_detailed.yaml',
        'Entity/my_tournaments.yaml',
        'Entity/player_claims_proposal.yaml',
        'Entity/tournament_moderation.yaml',
    ];

    /**
     * @throws JsonException
     */
    public function testDumpPages(): void
    {
        $client = static::createClient();
        $objects = self::loadFixtures(self::FIXTURES);
        $outputDir = dirname(__DIR__, 2) . '/var/preview';
        $this->resetOutputDir($outputDir);

        $manifest = [];
        foreach ($this->pages() as $role => $pages) {
            $this->loginAs($client, $role, $objects);
            $fragments = [];
            foreach ($pages as $name => $pathResolver) {
                $path = $pathResolver($objects);
                $html = $this->dump($client, $outputDir, $manifest, $role, $name, $path, null);
                foreach ($this->frameSources($html) as $frameId => $framePath) {
                    $fragments[$framePath] ??= $frameId;
                }
            }
            // Lazy Turbo Frames are fetched under the same role, so the preview
            // does not have to ask the dev server (no session, different DB).
            foreach ($fragments as $framePath => $frameId) {
                $name = 'frame_' . trim((string) preg_replace('/[^a-z0-9]+/i', '_', $framePath), '_');
                $this->dump($client, $outputDir, $manifest, $role, $name, $framePath, $frameId);
            }
        }

        file_put_contents(
            $outputDir . '/manifest.json',
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        self::assertNotEmpty($manifest);
    }

    /**
     * Role => page name => resolver of the URL path.
     * Add pages here when a new screen needs a visual check.
     *
     * @return array<string, array<string, callable(array<string, object>): string>>
     */
    private function pages(): array
    {
        return [
            'anonymous' => [
                'home' => static fn(): string => '/',
                'tournaments' => static fn(): string => '/tournaments',
                'teams' => static fn(): string => '/teams',
                'venues' => static fn(): string => '/venues',
                'license' => static fn(): string => '/license',
                'tournament' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId(),
                'team' => static fn(array $o): string => '/team/' . $o['team_alpha']->getId(),
                'venue' => static fn(array $o): string => '/venue/' . $o['venue_kyiv']->getId(),
            ],
            'player' => [
                'home' => static fn(): string => '/',
                'players' => static fn(): string => '/players',
                'player' => static fn(array $o): string => '/player/' . $o['player_shevchenko']->getId(),
                'tournament' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId(),
                'tournament_detailed' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId() . '/detailed',
                'tournament_sessions' => static fn(array $o): string => '/tournament/' . $o['tournament_detailed']->getId() . '/sessions',
                'my_team' => static fn(): string => '/my/team',
            ],
            'creator' => [
                'my_tournaments' => static fn(): string => '/my/tournaments',
                'my_tournament_new' => static fn(): string => '/my/tournaments/new',
                'my_tournament_edit' => static fn(array $o): string => '/my/tournaments/' . $o['tournament_draft']->getId() . '/edit',
                'my_venues' => static fn(): string => '/my/venues',
            ],
            'moderator' => [
                'moderator_player_claims' => static fn(): string => '/moderator/player-claims',
                'moderator_tournaments' => static fn(): string => '/moderator/tournaments',
                'moderator_venues' => static fn(): string => '/moderator/venues',
                'moderator_captain_claims' => static fn(): string => '/moderator/captain-claims',
            ],
        ];
    }

    /**
     * Requests a path and saves the response body and a manifest entry.
     *
     * @param string $outputDir Directory for the HTML files
     * @param list<array<string, int|string|null>> $manifest Manifest to append the entry to
     * @param string $role Role the client is logged in as
     * @param string $name Page name used in the file name
     * @param string $path URL path with query string
     * @param string|null $frameId Turbo Frame id when the path is a frame fragment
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
    ): string {
        $server = $frameId === null ? [] : ['HTTP_TURBO_FRAME' => $frameId];
        $client->request('GET', $path, [], [], $server);
        $response = $client->getResponse();
        $html = (string) $response->getContent();
        $file = sprintf('%s__%s.html', $role, $name);
        file_put_contents($outputDir . '/' . $file, $html);
        $manifest[] = [
            'role' => $role,
            'name' => $name,
            'path' => $path,
            'status' => $response->getStatusCode(),
            'file' => $file,
            'frame' => $frameId,
        ];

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

    /**
     * @param array<string, object> $objects
     */
    private function loginAs(KernelBrowser $client, string $role, array $objects): void
    {
        $client->getCookieJar()->clear();
        $userReference = match ($role) {
            'player' => 'user_with_player',
            'creator' => 'user_creator',
            'moderator' => 'user_moderator',
            'admin' => 'user_admin',
            default => null,
        };
        if ($userReference !== null) {
            $client->loginUser($objects[$userReference]);
        }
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
