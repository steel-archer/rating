<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\Tournament;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class DisputesControllerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/disputes.yaml',
    ];

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testDisputes(
        array $fixtures,
        ?string $loginAs,
        callable $uri,
        int $expectedStatus,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $client->request('GET', $uri($objects));

        static::assertResponseStatusCodeSame($expectedStatus);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'official can view disputes' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_dispute_jury',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'organizer can view disputes' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_dispute_rep',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'non-official can view published tournament disputes' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_dispute_other',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'anonymous can view published tournament disputes' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => null,
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];
        yield 'anonymous is redirected to login when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => null,
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 302,
        ];
        yield 'non-official denied when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => 'user_dispute_hidden_other',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 403,
        ];

        yield 'official can view when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => 'user_dispute_hidden_jury',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'representative can view when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => 'user_dispute_hidden_rep',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'co-representative who did not author the claim can view when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => 'user_dispute_hidden_corep',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'player who played can view when details hidden' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_hidden.yaml'],
            'loginAs' => 'user_dispute_hidden_player',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_hidden']->getId() . '/disputes',
            'expectedStatus' => 200,
        ];

        yield 'not found for unpublished tournament' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/disputes_unpublished.yaml'],
            'loginAs' => 'user_dispute_unpublished',
            'uri' => static fn(array $objects) => '/tournament/' . $objects['tournament_dispute_unpublished']->getId() . '/disputes',
            'expectedStatus' => 404,
        ];
    }
}
