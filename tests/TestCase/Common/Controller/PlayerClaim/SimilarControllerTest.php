<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\PlayerClaim;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class SimilarControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param array<string, string> $query
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testSimilar(
        array $query,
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

        $crawler = $client->request('GET', '/player-claim/similar?' . http_build_query($query));

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($crawler, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        $fixtures = [
            'Entity/base.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_similarity.yaml',
        ];

        yield 'anonymous gets redirected' => [
            'query' => ['lastName' => 'Адамс', 'firstName' => 'Тетяна'],
            'fixtures' => $fixtures,
            'loginAs' => null,
            'expectedStatus' => 302,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'typo in the name finds the free player with the data to fill the form' => [
            'query' => ['lastName' => 'Адамс', 'firstName' => 'Тетяна'],
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('turbo-frame#claim-similar[aria-live="polite"]'));

                // «Адамс Тетяна» is an exact match but already has an account, so it cannot be claimed.
                $buttons = $crawler->filter('button[data-player-claim-pick]');
                static::assertCount(1, $buttons);
                static::assertSame((string) $objects['player_sim_free']->getId(), $buttons->attr('data-player-claim-pick'));
                static::assertSame('Адамус', $buttons->attr('data-last-name'));
                static::assertSame('Тетяна', $buttons->attr('data-first-name'));
                static::assertSame('', $buttons->attr('data-patronymic'));
                static::assertSame('Київ', $buttons->attr('data-town-name'));
                static::assertSame('Україна', $buttons->attr('data-country-name'));
                static::assertSame((string) $objects['town_kyiv']->getId(), $buttons->attr('data-town-id'));
                static::assertSame((string) $objects['country_ukraine']->getId(), $buttons->attr('data-country-id'));
                static::assertStringContainsString('Адамус Тетяна', $crawler->filter('.claim-suggestions')->text());
            },
        ];

        yield 'swapped last and first names find the player' => [
            'query' => ['lastName' => 'Оксана', 'firstName' => 'Мельник'],
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $buttons = $crawler->filter('button[data-player-claim-pick]');
                static::assertCount(1, $buttons);
                static::assertSame((string) $objects['player_sim_swapped']->getId(), $buttons->attr('data-player-claim-pick'));
            },
        ];

        yield 'a name nobody resembles gives no suggestions' => [
            'query' => ['lastName' => 'Зовсім', 'firstName' => 'Інший'],
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('turbo-frame#claim-similar'));
                static::assertCount(0, $crawler->filter('button[data-player-claim-pick]'));
            },
        ];

        yield 'names that are too short give no suggestions' => [
            'query' => ['lastName' => 'А', 'firstName' => 'Т'],
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(1, $crawler->filter('turbo-frame#claim-similar'));
                static::assertCount(0, $crawler->filter('button[data-player-claim-pick]'));
            },
        ];

        yield 'no query gives no suggestions' => [
            'query' => [],
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('button[data-player-claim-pick]'));
            },
        ];
    }
}
