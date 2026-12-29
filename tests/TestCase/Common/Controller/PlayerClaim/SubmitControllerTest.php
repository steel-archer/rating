<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\PlayerClaim;

use App\Common\Entity\PlayerClaim;
use App\Common\Enum\PlayerClaimStatus;
use App\Common\Exception\PlayerClaimException;
use App\Common\Service\PlayerClaimService;
use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class SubmitControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testSubmit(
        array $fixtures,
        ?string $loginAs,
        callable $action,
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

        $action($client, $objects);

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'user submits new player claim' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'patronymic' => 'Тестович',
                    'townId' => $objects['town_kyiv']->getId(),
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertSame('Тестовий', $claims[0]->getLastName());
                static::assertSame('Гравець', $claims[0]->getFirstName());
                static::assertSame(PlayerClaimStatus::Pending, $claims[0]->getStatus());
                static::assertNull($claims[0]->getPlayer());
                static::assertSame('Київ', $claims[0]->getTown()?->getName());
            },
        ];

        yield 'names and a hand-typed town are stored with one kind of apostrophe' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => "Лук\u{02BC}яненко",
                    'firstName' => "Дар\u{2019}я",
                    'patronymic' => "Валер`янівна",
                    'townName' => "Кам\u{2019}янець-Подільський",
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertSame("Лук'яненко", $claims[0]->getLastName());
                static::assertSame("Дар'я", $claims[0]->getFirstName());
                static::assertSame("Валер'янівна", $claims[0]->getPatronymic());
                static::assertSame("Кам'янець-Подільський", $claims[0]->getTownName());
            },
        ];

        yield 'town picked from list without country returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townId' => $objects['town_kyiv']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(0, $claims);
            },
        ];

        yield 'user submits new player claim with new town and existing country' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townName' => 'Новомісто',
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertNull($claims[0]->getTown());
                static::assertSame('Новомісто', $claims[0]->getTownName());
                static::assertSame('Україна', $claims[0]->getCountry()?->getName());
            },
        ];

        yield 'user submits new player claim with country but no town' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertNull($claims[0]->getTown());
                static::assertNull($claims[0]->getTownName());
            },
        ];

        yield 'new town without country returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townName' => 'Новомісто',
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'new town with unknown countryId returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townName' => 'Новомісто',
                    'countryId' => $objects['country_ukraine']->getId() + 100000,
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(0, $claims);
            },
        ];

        yield 'user submits new player claim without town and country' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertSame('Тестовий', $claims[0]->getLastName());
                static::assertNull($claims[0]->getTown());
                static::assertNull($claims[0]->getTownName());
                static::assertNull($claims[0]->getCountry());
            },
        ];

        yield 'user claims an existing player with corrected data' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/countries_baltic.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'playerId' => $objects['player_lesya']->getId(),
                    'lastName' => 'Українко',
                    'firstName' => 'Леся',
                    'patronymic' => 'Петрівна',
                    'townId' => $objects['town_vilnius']->getId(),
                    'countryId' => $objects['country_lithuania']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertSame(PlayerClaimStatus::Pending, $claims[0]->getStatus());
                static::assertSame($objects['player_lesya']->getId(), $claims[0]->getPlayer()?->getId());
                // The values are a proposal: the player itself is not touched until a moderator approves.
                static::assertSame('Українко', $claims[0]->getLastName());
                static::assertSame('Леся', $claims[0]->getFirstName());
                static::assertSame('Петрівна', $claims[0]->getPatronymic());
                static::assertSame('Вільнюс', $claims[0]->getTown()?->getName());
                static::assertSame('Українка', $claims[0]->getPlayer()->getLastName());
                static::assertSame('Київ', $claims[0]->getPlayer()->getTown()?->getName());
            },
        ];

        yield 'user claims an existing player keeping the stored town and country' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'playerId' => $objects['player_lesya']->getId(),
                    'lastName' => 'Українка',
                    'firstName' => 'Леся',
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function (array $objects) {
                $claims = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]);
                static::assertCount(1, $claims);
                static::assertSame($objects['player_lesya']->getId(), $claims[0]->getPlayer()?->getId());
                static::assertNull($claims[0]->getTown());
            },
        ];

        yield 'another country for an existing player without a town returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/countries_baltic.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static function (KernelBrowser $client, array $objects) {
                $client->request(
                    'POST',
                    '/player-claim',
                    [],
                    [],
                    ['CONTENT_TYPE' => 'application/json'],
                    json_encode([
                        'playerId' => $objects['player_lesya']->getId(),
                        'lastName' => 'Українка',
                        'firstName' => 'Леся',
                        'countryId' => $objects['country_lithuania']->getId(),
                        'termsAccepted' => true,
                    ], JSON_THROW_ON_ERROR),
                );
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('player_claim.town_required', $body['error']);
            },
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                static::assertCount(0, static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]));
            },
        ];

        yield 'claim of a non-existent player returns 404' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'playerId' => 999999,
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'claim of a player who already has an account returns 404' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'playerId' => $objects['player_shevchenko']->getId(),
                    'lastName' => 'Шевченко',
                    'firstName' => 'Тарас',
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function (array $objects) {
                static::assertCount(0, static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->findBy(['user' => $objects['user_regular']]));
            },
        ];

        yield 'user with player gets 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['lastName' => 'Test'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'user with pending claim gets 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['lastName' => 'Test'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'anonymous gets redirected' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['lastName' => 'Test'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'PlayerClaimException returns 422 with message' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townId' => $objects['town_kyiv']->getId(),
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(PlayerClaimService::class);
                $stub->method('submit')->willThrowException(new PlayerClaimException('Заявку вже подано'));
                static::getContainer()->set(PlayerClaimService::class, $stub);
            },
        ];

        yield 'terms not accepted returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townId' => $objects['town_kyiv']->getId(),
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => false,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'throwable returns 500' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/player-claim',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => 'Тестовий',
                    'firstName' => 'Гравець',
                    'townId' => $objects['town_kyiv']->getId(),
                    'countryId' => $objects['country_ukraine']->getId(),
                    'termsAccepted' => true,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(PlayerClaimService::class);
                $stub->method('submit')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(PlayerClaimService::class, $stub);
            },
        ];
    }
}
