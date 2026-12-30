<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\PlayerClaim;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class SearchControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testSearch(
        string $uri,
        array $fixtures,
        ?string $loginAs,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $crawler = $client->request('GET', $uri);

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($crawler, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous gets redirected' => [
            'uri' => '/player-claim/search',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 302,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'logged in user searches free players' => [
            'uri' => '/player-claim/search?lastName=%D0%A4%D1%80%D0%B0%D0%BD',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // Franko is free (no user linked), Shevchenko is taken by user_with_player
                static::assertStringContainsString('Франко', $crawler->text());
                // The button carries the stored data that fills the claim form.
                $button = $crawler->filter('button[data-player-claim-pick]');
                static::assertCount(1, $button);
                static::assertSame((string) $objects['player_franko']->getId(), $button->attr('data-player-claim-pick'));
                static::assertSame('Франко', $button->attr('data-last-name'));
                static::assertSame('Іван', $button->attr('data-first-name'));
                static::assertSame('Якович', $button->attr('data-patronymic'));
                static::assertSame('Львів', $button->attr('data-town-name'));
                static::assertSame('Україна', $button->attr('data-country-name'));
            },
        ];

        yield 'search with firstName and patronymic filters' => [
            'uri' => '/player-claim/search?firstName=%D0%86%D0%B2%D0%B0%D0%BD&patronymic=%D0%AF%D0%BA%D0%BE%D0%B2',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertStringContainsString('Франко', $crawler->text());
            },
        ];

        yield 'free player is found with any apostrophe' => [
            'uri' => '/player-claim/search?lastName=' . rawurlencode("Лук\u{02BC}яненко"),
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('table tbody tr'));
                static::assertStringContainsString("Лук'яненко", $crawler->filter('table tbody')->text());
            },
        ];

        yield 'search with no results' => [
            'uri' => '/player-claim/search?lastName=%D0%9D%D0%B5%D1%96%D1%81%D0%BD%D1%83%D1%94',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('table tbody tr'));
            },
        ];
    }
}
