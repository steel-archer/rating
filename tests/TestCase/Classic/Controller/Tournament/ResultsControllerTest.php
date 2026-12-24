<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Tournament;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Classic\Service\TournamentResultService;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ResultsControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testResults(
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
        yield 'anonymous sees results without squads' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(3, $rows);
                static::assertStringContainsString('Зоряні Леви', $rows->eq(0)->text());
                static::assertSame('30/36', trim($rows->eq(0)->filter('td')->eq(5)->text()));
                // squad column, toggle buttons and player names are not rendered
                static::assertCount(6, $crawler->filter('table thead th'));
                static::assertCount(0, $crawler->filter('[data-toggle-squad], [data-toggle-all-squads], .squad-list'));
                static::assertCount(0, $crawler->filter('tr.squad-weak'));
                static::assertSelectorTextContains('.hint', 'доступні після входу');
                static::assertCount(1, $crawler->filter('.hint a[href="/connect/google"]'));
                static::assertStringNotContainsString('Шевченко', $crawler->text());
                static::assertCount(0, $crawler->filter('a[href^="/player/"]'));
                // team names stay clickable
                static::assertGreaterThan(0, $crawler->filter('a[href^="/team/"]')->count());
            },
        ];

        yield 'teams without a squad are marked as unknown' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes.yaml'],
            'loginAs' => 'user_dispute_other',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(2, $crawler->filter('table tbody tr'));
                static::assertCount(2, $crawler->filter('table tbody .squad-unknown'));
                static::assertSelectorTextContains('.squad-unknown', 'Склад невідомий');
                static::assertCount(0, $crawler->filter('[data-toggle-squad], .squad-list'));
            },
        ];
        yield 'results sorted by score desc with calculated places' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                // 3 teams: beta(30), alpha(25), gamma(20)
                static::assertCount(3, $rows);

                // 1st place: Beta with one-time name, score 30/36
                $first = $rows->eq(0);
                $first->filter('td')->eq(0)->text()
                    |> trim(...)
                    |> (static fn($x) => static::assertSame('1', $x));
                $hintCell = $first->filter('td')->eq(1);
                static::assertStringContainsString('^', $hintCell->text());
                static::assertStringContainsString('Бета', $hintCell->filter('span')->attr('data-tooltip'));
                $teamCell = $first->filter('td')->eq(3);
                static::assertStringContainsString('Зоряні Леви', $teamCell->text());
                static::assertCount(1, $teamCell->filter('em'));
                static::assertSame('30/36', trim($first->filter('td')->eq(5)->text()));

                // 2nd place: Alpha, score 25/36 (no one-time name)
                $second = $rows->eq(1);
                $second->filter('td')->eq(0)->text()
                    |> trim(...)
                    |> (static fn($x) => static::assertSame('2', $x));
                static::assertSame('', trim($second->filter('td')->eq(1)->text()));
                static::assertStringContainsString('Альфа', $second->filter('td')->eq(3)->text());
                static::assertCount(0, $second->filter('td')->eq(3)->filter('em'));
                static::assertSame('25/36', trim($second->filter('td')->eq(5)->text()));

                // 3rd place: Gamma, score 20/36
                $third = $rows->eq(2);
                $third->filter('td')->eq(0)->text()
                    |> trim(...)
                    |> (static fn($x) => static::assertSame('3', $x));
                static::assertStringContainsString('Гамма', $third->filter('td')->eq(3)->text());
                static::assertSame('20/36', trim($third->filter('td')->eq(5)->text()));

                // town displayed
                static::assertStringContainsString('Львів', $first->filter('td')->eq(4)->text());
                static::assertStringContainsString('Київ', $second->filter('td')->eq(4)->text());

                // online column: Kyiv session is online, Lviv is not
                // Beta is from Lviv session (offline)
                static::assertSame('', trim($first->filter('td')->eq(2)->text()));
                // Alpha and Gamma are from Kyiv session (online)
                static::assertSame('On', trim($second->filter('td')->eq(2)->text()));
                static::assertSame('On', trim($third->filter('td')->eq(2)->text()));
            },
        ];

        yield 'results for tournament with single team' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_autumn']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                $rows->eq(0)->filter('td')->eq(0)->text()
                    |> trim(...)
                    |> (static fn($x) => static::assertSame('1', $x));
                static::assertStringContainsString('Альфа', $rows->eq(0)->filter('td')->eq(3)->text());
                static::assertSame('40/60', trim($rows->eq(0)->filter('td')->eq(5)->text()));
            },
        ];

        yield 'results empty for tournament without teams' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_empty']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_empty.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(0, $rows);
            },
        ];

        yield 'not found for non-existent tournament' => [
            'method' => 'GET',
            'uri' => '/tournament/999999/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'service unavailable on throwable' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_spring']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentResultService::class);
                $stub->method('getResults')->willThrowException(new RuntimeException('DB down'));
                static::getContainer()->set(TournamentResultService::class, $stub);
            },
        ];

        yield 'hidden results show notice for regular user' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_hidden_results']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments_hidden.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('table'));
            },
        ];

        yield 'hidden results visible to organizer' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_hidden_results']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments_hidden.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(2, $rows);
            },
        ];

        yield 'unpublished tournament - regular player gets 404' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_player',
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'unpublished tournament - anonymous gets 404' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 404,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];
        yield 'unpublished tournament - organizer sees results' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
            },
        ];

        yield 'unpublished tournament - moderator sees results' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_unpublished']->getId() . '/results',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournament_unpublished_results.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_moderator',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
            },
        ];
    }
}
