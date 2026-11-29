<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Team;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Classic\Service\TeamService;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ShowControllerTest extends WebTestCase
{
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

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous sees team without squads' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_alpha']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Альфа');
                // base squads and any player names are hidden
                $text = $crawler->text();
                static::assertStringNotContainsString('Базові склади', $text);
                static::assertStringNotContainsString('Шевченко', $text);
                static::assertStringNotContainsString('Українка', $text);
                static::assertStringNotContainsString('(к)', $text);
                static::assertSelectorTextContains('.hint', 'доступні після входу');
                static::assertCount(1, $crawler->filter('.hint a[href="/connect/google"]'));
                static::assertCount(0, $crawler->filter('a[href^="/player/"]'));
                // tournament history is still available
                static::assertCount(1, $crawler->filter('turbo-frame#team-tournaments'));
                // anonymous cannot submit a captain claim
                static::assertCount(0, $crawler->filter('#captain-claim-toggle'));
            },
        ];

        yield 'user without a player sees a hint to link a profile instead of squads' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_alpha']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('.hint', 'після прив’язки профілю гравця');
                static::assertCount(1, $crawler->filter('.hint a[href="/player-claim"]'));
                static::assertStringNotContainsString('Шевченко', $crawler->text());
            },
        ];
        yield 'show team with squad, captain and tournaments' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_alpha']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // name, town and country in h1
                static::assertSelectorTextContains('h1', 'Альфа');
                static::assertSelectorTextContains('h1', 'Київ');
                static::assertSelectorTextContains('h1', 'Україна');

                // squad: Shevchenko (captain) and Lesya
                $card = $crawler->filter('.card');
                static::assertStringContainsString('Шевченко', $card->text());
                static::assertStringContainsString('Українка', $card->text());
                static::assertStringContainsString('(к)', $card->text());

                // season name
                static::assertStringContainsString('2025-2026', $card->text());

                // turbo-frame for tournaments (calculated tournamentCount > 0)
                $frame = $crawler->filter('turbo-frame#team-tournaments');
                static::assertCount(1, $frame);
                static::assertStringContainsString('/tournaments', $frame->attr('src'));
            },
        ];

        yield 'show team without squad' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_gamma']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSelectorTextContains('h1', 'Гамма');
                // no squad section (no TeamPlayer for Gamma)
                static::assertStringNotContainsString('(к)', $crawler->text());
            },
        ];

        yield 'captain claim button visible for eligible player' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_gamma']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler) {
                static::assertCount(1, $crawler->filter('#captain-claim-toggle'));
            },
        ];

        yield 'captain claim button hidden for captain of another team' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_beta']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler) {
                static::assertCount(0, $crawler->filter('#captain-claim-toggle'));
            },
        ];

        yield 'not found for non-existent team' => [
            'method' => 'GET',
            'uri' => '/team/999999',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'not found for non-numeric id' => [
            'method' => 'GET',
            'uri' => '/team/abc',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'service unavailable on throwable' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/team/' . $objects['team_alpha']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, $client) {
                $client->disableReboot();
                $stub = $test->createStub(TeamService::class);
                $stub->method('get')->willThrowException(new RuntimeException('DB down'));
                static::getContainer()->set(TeamService::class, $stub);
            },
        ];
    }
}
