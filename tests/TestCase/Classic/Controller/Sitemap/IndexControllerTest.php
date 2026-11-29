<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Sitemap;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class IndexControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testSitemap(
        array $fixtures,
        string $method,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        $client->request($method, '/sitemap.xml');

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous sees static pages, published tournaments and teams without drafts' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_tournaments.yaml'],
            'method' => 'GET',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                static::assertStringStartsWith(
                    'application/xml',
                    (string) $client->getResponse()->headers->get('Content-Type'),
                );
                $content = (string) $client->getResponse()->getContent();
                $xml = simplexml_load_string($content);
                static::assertNotFalse($xml);
                $locations = array_map(
                    static fn($url): string => (string) $url->loc,
                    iterator_to_array($xml->url, false),
                );

                foreach (['http://localhost/', 'http://localhost/tournaments', 'http://localhost/teams', 'http://localhost/venues'] as $page) {
                    static::assertContains($page, $locations);
                }
                static::assertContains(
                    'http://localhost/tournament/' . $objects['tournament_published']->getId(),
                    $locations,
                );
                static::assertContains(
                    'http://localhost/team/' . $objects['team_alpha']->getId(),
                    $locations,
                );
                static::assertContains(
                    'http://localhost/venue/' . $objects['venue_kyiv']->getId(),
                    $locations,
                );
                static::assertNotContains(
                    'http://localhost/tournament/' . $objects['tournament_draft']->getId(),
                    $locations,
                );
                // Player pages require a login, so they never appear in the sitemap.
                static::assertStringNotContainsString('/player', $content);
            },
        ];
        yield 'unapproved venues are not listed' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_venues.yaml'],
            'method' => 'GET',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $content = (string) $client->getResponse()->getContent();
                static::assertStringContainsString(
                    '/venue/' . $objects['venue_approved_owned']->getId() . '<',
                    $content,
                );
                static::assertStringNotContainsString(
                    '/venue/' . $objects['venue_pending']->getId() . '<',
                    $content,
                );
            },
        ];
        yield 'sitemap POST not allowed' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'method' => 'POST',
            'expectedStatus' => 405,
            'afterCallback' => static function () {
            },
        ];
    }
}
