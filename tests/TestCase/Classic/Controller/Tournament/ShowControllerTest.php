<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Tournament;

use App\Classic\Enum\TournamentDocumentVisibility;
use App\Tests\FixturesTrait;
use App\Tests\TestCase\Classic\Controller\My\Tournament\Document\DocumentTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Classic\Service\TournamentService;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ShowControllerTest extends WebTestCase
{
    use DocumentTestTrait;
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testShow(
        string $method,
        string|callable $uri,
        array $fixtures,
        ?string $loginAs,
        int $expectedStatus,
        callable $afterCallback,
        ?callable $mockSetup = null,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        if ($mockSetup !== null) {
            $mockSetup($this, $client);
        }

        $resolvedUri = is_callable($uri) ? $uri($objects) : $uri;
        $crawler = $client->request($method, $resolvedUri);

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($crawler, $objects);
    }

    public function testShowListsOnlyOpenDocuments(): void
    {
        $client = static::createClient();
        $objects = self::loadFixtures(['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_tournaments.yaml']);
        $tournamentId = $objects['tournament_published']->getId();
        $openId = self::createDocumentDirectly($tournamentId, TournamentDocumentVisibility::Open);
        $closedId = self::createDocumentDirectly($tournamentId);
        $client->loginUser($objects['user_with_player']);

        $crawler = $client->request('GET', '/tournament/' . $tournamentId);

        static::assertResponseIsSuccessful();
        // Turbo would request the file twice.
        static::assertCount(1, $crawler->filter('a[href="/tournament/documents/' . $openId . '/download"][data-turbo="false"]'));
        static::assertCount(0, $crawler->filter('a[href*="/documents/' . $closedId . '/download"]'));
        // Only the question package is downloaded with a warning.
        static::assertCount(0, $crawler->filter('a.package-link'));
    }

    public function testShowHidesDocumentsBlockWithoutOpenDocuments(): void
    {
        $client = static::createClient();
        $objects = self::loadFixtures(['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_tournaments.yaml']);
        $tournamentId = $objects['tournament_published']->getId();
        self::createDocumentDirectly($tournamentId);
        $client->loginUser($objects['user_with_player']);

        $crawler = $client->request('GET', '/tournament/' . $tournamentId);

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('.document-entry'));
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous sees tournament card without player links' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Весняний кубок');
                static::assertCount(0, $crawler->filter('a[href^="/player/"]'));
            },
        ];

        yield 'officials of one role are separated by commas without a space before them' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_multi_jury']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_multi_jury.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $jury = $crawler->filter('.card-grow dd')->first()->text() |> trim(...);
                static::assertMatchesRegularExpression(
                    '/^[^,]+[^\s,], [^,]+[^\s,], [^,]+[^\s,]$/u',
                    preg_replace('/\s+/u', ' ', $jury),
                );
                static::assertStringNotContainsString(' ,', $jury);
                static::assertStringContainsString('Шевченко', $jury);
                static::assertStringContainsString('Франко', $jury);
                static::assertStringContainsString('Українка', $jury);
            },
        ];
        yield 'show tournament with calculated fields' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Весняний кубок');

                $card = $crawler->filter('.card dl');

                // toursCount
                static::assertStringContainsString('3', $card->text());
                // questionsPerTour
                static::assertStringContainsString('12', $card->text());
                // difficulty
                static::assertStringContainsString('3.5', $card->text());
                // trueDl
                static::assertStringContainsString('2.8', $card->text());

                // teamCount: 3 teams (alpha, beta, gamma) — calculated
                $ddTexts = $card->filter('dd')->each(fn(Crawler $dd) => $dd->text() |> trim(...));
                static::assertContains('3', $ddTexts, 'Expected teamCount=3 in card');

                // sessionCount: 2 sessions (Kyiv + Lviv) — calculated
                $sessionLink = $crawler->filter('a[href*="/sessions"]');
                static::assertStringContainsString('2', $sessionLink->text());

                // officials: Shevchenko as organizer, Franko as editor
                $officialsCard = $crawler->filter('.card-grow');
                static::assertStringContainsString('Шевченко', $officialsCard->text());
                static::assertStringContainsString('Франко', $officialsCard->text());

                // deadlines
                static::assertStringContainsString('14.03.2025', $card->text());
                static::assertStringContainsString('17.03.2025', $card->text());
                static::assertStringContainsString('19.03.2025', $card->text());
                static::assertStringContainsString('18.03.2025', $card->text());

                // dates in meta
                static::assertStringContainsString('01.03.2025', $crawler->filter('.meta')->text());
                static::assertStringContainsString('15.03.2025', $crawler->filter('.meta')->text());
            },
        ];

        yield 'show tournament with 1 team and 1 session' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_autumn']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Осінній бриз');
                static::assertStringContainsString('10.10.2024', $crawler->filter('.meta')->text());
                static::assertStringContainsString('4.2', $crawler->filter('.card dl')->text());
            },
        ];

        yield 'show tournament with no teams or sessions' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_empty']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_empty.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Порожній турнір');
                // no turbo-frame for results (teamCount = 0)
                static::assertCount(0, $crawler->filter('turbo-frame#tournament-results'));
            },
        ];

        yield 'show tournament with discussion link displays it' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $link = $crawler->filter('a[href="https://discuss.example.com/spring-cup"]');
                static::assertCount(1, $link);
                // The label is clickable; the raw URL is not printed as visible text.
                static::assertSame('Перейти', trim($link->text()));
                static::assertStringNotContainsString('discuss.example.com', $crawler->filter('.card dl')->text());
            },
        ];

        yield 'show tournament without discussion link hides it' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_autumn']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $link = $crawler->filter('a[href*="discuss"]');
                static::assertCount(0, $link);
            },
        ];

        yield 'show tournament refuses to render an unsafe discussion link' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unsafe_link']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unsafe_link.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // The javascript: scheme is stripped by safe_url, so no anchor is rendered for it.
                static::assertCount(0, $crawler->filter('a[href^="javascript:"]'));
                static::assertStringNotContainsString('javascript:alert(1)', $crawler->html());
            },
        ];

        yield 'venue representative sees session claim button when registration is open' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_festival']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $tournamentId = $objects['tournament_festival']->getId();
                $button = $crawler->filter(
                    '.tournament-actions a[href="/my/session-claims/create/' . $tournamentId . '"]',
                );
                static::assertCount(1, $button, 'Expected session claim button on tournament page');
                static::assertStringContainsString('Подати заявку на відіграш', $button->text());
            },
        ];

        yield 'non-representative sees approved-venue hint instead of the button' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_festival']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(
                    0,
                    $crawler->filter('a[href*="/my/session-claims/create/"]'),
                    'Non-representative must not see the session claim button',
                );

                // Instead of a hidden button, the player is guided to their venues.
                $hint = $crawler->filter('.flash-info a[href="/my/venues"]');
                static::assertCount(1, $hint, 'Expected approved-venue hint for player without a venue');
            },
        ];

        yield 'session claim button hidden when registration is closed' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(
                    0,
                    $crawler->filter('a[href*="/my/session-claims/create/"]'),
                    'Session claim button must be hidden when registration is closed',
                );
            },
        ];

        yield 'representative with a single session sees a direct shortcut' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            // Shevchenko represents venue_kyiv and holds exactly one session
            // (session_spring_kyiv) of this tournament. Registration is closed,
            // so only the shortcut shows up, not the create button.
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $sessionId = $objects['session_spring_kyiv']->getId();
                $shortcut = $crawler->filter(
                    '.tournament-actions a[href="/my/session-claims/' . $sessionId . '/edit"]',
                );
                static::assertCount(1, $shortcut, 'Expected a direct shortcut to the single session');
                static::assertStringContainsString('Мій відіграш', $shortcut->text());

                // A single session links straight to it, never to the list.
                static::assertCount(
                    0,
                    $crawler->filter('.tournament-actions a[href="/my/session-claims"]'),
                );
            },
        ];

        yield 'representative with many sessions is sent to the claims list' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_rep_multi']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_rep_multi.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $shortcut = $crawler->filter('.tournament-actions a[href="/my/session-claims"]');
                static::assertCount(1, $shortcut, 'Expected a shortcut to the claims list for many sessions');
                // Count is surfaced to the player.
                static::assertStringContainsString('2', $shortcut->text());
                static::assertStringContainsString('Мої відіграші', $shortcut->text());
            },
        ];

        yield 'representative without sessions of this tournament sees no shortcut' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_festival']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            // Festival is centralized with no sessions; Shevchenko is a
            // representative but manages nothing here. Only the create button
            // (registration open) remains, no "my sessions" shortcut.
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // No single-session shortcut (links end with /edit) ...
                static::assertCount(
                    0,
                    $crawler->filter('.tournament-actions a[href$="/edit"]'),
                    'A representative with no sessions here must not see a session shortcut',
                );
                // ... and no "go to the list" shortcut either.
                static::assertCount(
                    0,
                    $crawler->filter('.tournament-actions a[href="/my/session-claims"]'),
                );
                // The create button is still there (registration is open).
                static::assertCount(
                    1,
                    $crawler->filter('.tournament-actions a[href*="/my/session-claims/create/"]'),
                );
            },
        ];

        yield 'non-representative never sees a session shortcut' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            // Kotsubynsky represents no venue, so no shortcut regardless of sessions.
            'loginAs' => 'user_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(
                    0,
                    $crawler->filter('.tournament-actions a[href*="/my/session-claims"]'),
                    'A non-representative must not see any session shortcut',
                );
            },
        ];

        yield 'not found for non-existent tournament' => [
            'method' => 'GET',
            'uri' => '/tournament/999999',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'not found for non-numeric id' => [
            'method' => 'GET',
            'uri' => '/tournament/abc',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'unpublished tournament not accessible by non-owner non-moderator' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_draft']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_draft.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'unpublished tournament accessible by creator' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_draft']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_draft.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Чернетка');
            },
        ];

        yield 'unpublished tournament accessible by co-organizer' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_draft']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_draft.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_draft_coorganizer',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Чернетка');
            },
        ];

        yield 'service unavailable on throwable' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentService::class);
                $stub->method('get')->willThrowException(new RuntimeException('DB down'));
                static::getContainer()->set(TournamentService::class, $stub);
            },
        ];
    }
}
