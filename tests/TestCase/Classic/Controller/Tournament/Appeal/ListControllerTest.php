<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Tournament\Appeal;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ListControllerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/appeals.yaml',
    ];

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testList(
        array $fixtures,
        ?string $loginAs,
        callable $uri,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $client->request('GET', $uri($objects));

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'player sees appeals table with existing appeal' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_appeal_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal']->getId() . '/appeals',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertSelectorExists('table tbody tr');
                static::assertSelectorTextContains('table tbody tr td', 'На зняття');
            },
        ];

        yield 'jury sees appeals' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_appeal_jury',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal']->getId() . '/appeals',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertSelectorExists('table tbody tr');
            },
        ];

        yield 'submit button shown when appeal deadline open' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_appeal_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal']->getId() . '/appeals',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertSelectorExists('a.btn');
            },
        ];

        yield 'anonymous sees appeals without submit button' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => null,
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal']->getId() . '/appeals',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertSelectorExists('table tbody tr');
                static::assertSelectorNotExists('a.btn');
            },
        ];

        yield 'not found for unpublished tournament' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/appeals_draft.yaml',
            ],
            'loginAs' => 'user_appeal_draft_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal_draft']->getId() . '/appeals',
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'centralized tournament hides create appeal button' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/appeals_centralized.yaml',
            ],
            'loginAs' => 'user_appeal_cen_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_appeal_centralized']->getId() . '/appeals',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertSelectorNotExists('a.btn[href*="appeals/create"]');
            },
        ];
    }
}
