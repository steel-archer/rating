<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\Player;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Common\Repository\PlayerRepository;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ListControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testList(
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
        yield 'anonymous gets redirected' => [
            'method' => 'GET',
            'uri' => '/players/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 302,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'list shows players with towns and current team' => [
            'method' => 'GET',
            'uri' => '/players/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(4, $rows);

                // sorted by lastName ASC: Kotsubynsky, Ukrainka, Franko, Shevchenko
                $names = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(0)->text() |> trim(...));
                static::assertStringContainsString('Коцюбинський', $names[0]);
                static::assertStringContainsString('Українка', $names[1]);
                static::assertStringContainsString('Франко', $names[2]);
                static::assertStringContainsString('Шевченко', $names[3]);

                // countries (column added before town)
                $countries = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(1)->text() |> trim(...));
                static::assertContains('Україна', $countries);

                // towns
                $towns = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(2)->text() |> trim(...));
                static::assertContains('Київ', $towns);
                static::assertContains('Львів', $towns);

                // Shevchenko has team Alpha (captain in current season)
                static::assertStringContainsString('Альфа', $rows->eq(3)->filter('td')->eq(3)->text());
            },
        ];

        yield 'list filters by lastName' => [
            'method' => 'GET',
            'uri' => '/players/list?lastName=%D0%A4%D1%80%D0%B0%D0%BD',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Франко', $rows->eq(0)->text());
            },
        ];

        yield 'list filters by patronymic' => [
            'method' => 'GET',
            'uri' => '/players/list?patronymic=%D0%AF%D0%BA%D0%BE%D0%B2',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Франко', $rows->eq(0)->text());
            },
        ];

        yield 'list filters by townId' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/players/list?townId=' . $objects['town_kyiv']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(3, $rows);
            },
        ];

        yield 'list filters by countryId' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/players/list?countryId=' . $objects['country_ukraine']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/countries_baltic.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // Only Ukrainian players; the Lithuanian player is filtered out.
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(4, $rows);
                static::assertStringNotContainsString('Каспаравічюс', $rows->text());
            },
        ];

        yield 'list filters by foreign countryId' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/players/list?countryId=' . $objects['country_lithuania']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/countries_baltic.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Каспаравічюс', $rows->eq(0)->text());
                static::assertStringContainsString('Литва', $rows->eq(0)->filter('td')->eq(1)->text());
            },
        ];

        yield 'list empty when no players match filter' => [
            'method' => 'GET',
            'uri' => '/players/list?lastName=Неіснуючий',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('table tbody tr td a'));
            },
        ];

        yield 'last name is found with any apostrophe' => [
            'method' => 'GET',
            'uri' => '/players/list?lastName=' . rawurlencode("Лук\u{02BC}ян"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Лук'яненко", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'first name is found with any apostrophe' => [
            'method' => 'GET',
            'uri' => '/players/list?firstName=' . rawurlencode("Дем'ян"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Демʼян", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'patronymic is found with any apostrophe' => [
            'method' => 'GET',
            'uri' => '/players/list?patronymic=' . rawurlencode("В\u{2019}ячесл"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Вʼячеславович", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'POST not allowed' => [
            'method' => 'POST',
            'uri' => '/players/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 405,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'service unavailable on throwable' => [
            'method' => 'GET',
            'uri' => '/players/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, $client) {
                $client->disableReboot();
                $stub = $test->createStub(PlayerRepository::class);
                $stub->method('findForList')->willThrowException(new RuntimeException('DB down'));
                static::getContainer()->set(PlayerRepository::class, $stub);
            },
        ];
    }
}
