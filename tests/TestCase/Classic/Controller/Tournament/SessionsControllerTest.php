<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Tournament;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class SessionsControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testSessions(
        array $fixtures,
        ?string $loginAs,
        string|callable $uri,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $resolvedUri = is_callable($uri) ? $uri($objects) : $uri;
        $crawler = $client->request('GET', $resolvedUri);

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($crawler, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous sees sessions page' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Весняний кубок');
            },
        ];

        yield 'sessions page renders tournament name' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Весняний кубок');
                $frame = $crawler->filter('turbo-frame#tournament-sessions');
                static::assertCount(1, $frame);
                static::assertStringContainsString('/sessions/list', $frame->attr('src'));
            },
        ];

        yield 'unpublished tournament - regular player gets 404' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/sessions',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertStringNotContainsString('Неопублікований турнір з результатами', $crawler->html());
            },
        ];

        yield 'unpublished tournament - organizer sees sessions page' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Неопублікований турнір з результатами');
            },
        ];

        yield 'unpublished tournament - moderator sees sessions page' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_moderator',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Неопублікований турнір з результатами');
            },
        ];

        yield 'not found for non-existent tournament' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'uri' => '/tournament/999999/sessions',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'shows submit link for representative' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/session_claims.yaml'],
            'loginAs' => 'user_representative',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_session_test']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $link = $crawler->filter('a[href*="/my/session-claims/create/"]');
                static::assertCount(1, $link);
            },
        ];

        yield 'no submit link but venue hint for player without approved venue' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/session_claims.yaml'],
            'loginAs' => 'user_other',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_session_test']->getId() . '/sessions',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $link = $crawler->filter('a[href*="/my/session-claims/create/"]');
                static::assertCount(0, $link);

                // The player is prompted to get an approved venue instead.
                $hint = $crawler->filter('.flash-info a[href="/my/venues"]');
                static::assertCount(1, $hint);
            },
        ];
    }
}
