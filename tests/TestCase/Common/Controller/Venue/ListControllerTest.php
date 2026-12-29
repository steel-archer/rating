<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\Venue;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Common\Repository\VenueRepository;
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
        yield 'anonymous sees venues' => [
            'method' => 'GET',
            'uri' => '/venues/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertStringContainsString('Квіз-бар Київ', $crawler->filter('table tbody')->text());
            },
        ];

        yield 'list shows venues with towns and countries' => [
            'method' => 'GET',
            'uri' => '/venues/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(2, $rows);

                // sorted by name ASC
                $names = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(0)->text() |> trim(...));
                static::assertStringContainsString('Арт-простір Львів', $names[0]);
                static::assertStringContainsString('Квіз-бар Київ', $names[1]);

                // towns
                $towns = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(1)->text() |> trim(...));
                static::assertContains('Київ', $towns);
                static::assertContains('Львів', $towns);

                // country
                $countries = $rows->each(fn(Crawler $row) => $row->filter('td')->eq(2)->text() |> trim(...));
                static::assertSame(['Україна', 'Україна'], $countries);
            },
        ];

        yield 'list filters by name' => [
            'method' => 'GET',
            'uri' => '/venues/list?name=%D0%90%D1%80%D1%82',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Арт-простір Львів', $rows->eq(0)->text());
            },
        ];

        yield 'list filters by representative name' => [
            'method' => 'GET',
            'uri' => '/venues/list?representative=%D0%A8%D0%B5%D0%B2%D1%87',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Квіз-бар Київ', $rows->eq(0)->text());
            },
        ];

        yield 'list filters by townId' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/venues/list?townId=' . $objects['town_kyiv']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Квіз-бар Київ', $rows->eq(0)->text());
            },
        ];

        yield 'list filters by countryId' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/venues/list?countryId=' . $objects['country_ukraine']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(2, $crawler->filter('table tbody tr'));
            },
        ];

        yield 'list shows all venues including online by default' => [
            'method' => 'GET',
            'uri' => '/venues/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/venues_online.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(3, $rows);
                static::assertStringContainsString('Онлайн-майданчик Discord', $crawler->filter('table tbody')->text());
            },
        ];

        yield 'offline mode excludes online venues' => [
            'method' => 'GET',
            'uri' => '/venues/list?mode=offline',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/venues_online.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(2, $rows);
                static::assertStringNotContainsString('Онлайн-майданчик Discord', $crawler->filter('table tbody')->text());
            },
        ];

        yield 'online mode shows only online venues' => [
            'method' => 'GET',
            'uri' => '/venues/list?mode=online',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/venues_online.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Онлайн-майданчик Discord', $rows->eq(0)->text());
            },
        ];

        yield 'online mode ignores town and country filters' => [
            'method' => 'GET',
            'uri' => static fn(array $objects) => '/venues/list?mode=online&townId='
                . $objects['town_kyiv']->getId()
                . '&countryId=' . $objects['country_ukraine']->getId(),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/venues_online.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $rows = $crawler->filter('table tbody tr');
                static::assertCount(1, $rows);
                static::assertStringContainsString('Онлайн-майданчик Discord', $rows->eq(0)->text());
            },
        ];

        yield 'list empty when no venues match filter' => [
            'method' => 'GET',
            'uri' => '/venues/list?name=Неіснуючий',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('table tbody tr td a'));
            },
        ];

        yield 'name is found with any apostrophe' => [
            'method' => 'GET',
            'uri' => '/venues/list?name=' . rawurlencode("Кав'яр"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Кав’ярня", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'representative is found with any apostrophe' => [
            'method' => 'GET',
            'uri' => '/venues/list?representative=' . rawurlencode("Солов'ян"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Кав’ярня", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'POST not allowed' => [
            'method' => 'POST',
            'uri' => '/venues/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 405,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'service unavailable on throwable' => [
            'method' => 'GET',
            'uri' => '/venues/list',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, $client) {
                $client->disableReboot();
                $stub = $test->createStub(VenueRepository::class);
                $stub->method('findForList')->willThrowException(new RuntimeException('DB down'));
                static::getContainer()->set(VenueRepository::class, $stub);
            },
        ];
    }
}
