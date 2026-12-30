<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\Moderator\PlayerClaim;

use App\Classic\Service\PlayerService;
use App\Common\Entity\Player;
use App\Common\Entity\PlayerChange;
use App\Common\Entity\PlayerClaim;
use App\Common\Entity\User;
use App\Common\Enum\PlayerClaimStatus;
use App\Common\Repository\TownRepository;
use App\Common\Service\PlayerClaimService;
use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class PlayerClaimApproveControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testApprove(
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

    public function testLinkingToExistingPlayerRefreshesCachedProfile(): void
    {
        $client = static::createClient();
        // The cache lives in the container, so it has to survive between the requests.
        $client->disableReboot();
        $objects = self::loadFixtures([
            'Entity/base.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_duplicate.yaml',
        ]);
        $client->loginUser($objects['user_admin']);

        $playerService = static::getContainer()->get(PlayerService::class);
        $playerId = $objects['player_duplicate_free']->getId();

        // Warm the cache: the profile is served with the old town and no patronymic.
        static::assertSame('Київ', $playerService->get($playerId)->townName);
        static::assertSame('Дублікатенко Петро', $playerService->get($playerId)->fullName);

        $client->request(
            'POST',
            '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['playerId' => $playerId], JSON_THROW_ON_ERROR),
        );

        static::assertResponseStatusCodeSame(200);
        $profile = $playerService->get($playerId);
        static::assertSame('Львів', $profile->townName);
        static::assertSame('Дублікатенко Петро Олегович', $profile->fullName);
    }

    public function testApprovingCorrectionsRefreshesCachedProfileAndRecordsChanges(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $objects = self::loadFixtures([
            'Entity/base.yaml',
            'Entity/countries_baltic.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_proposal.yaml',
        ]);
        $client->loginUser($objects['user_admin']);

        $playerService = static::getContainer()->get(PlayerService::class);
        $playerId = $objects['player_proposal_partial']->getId();
        // Warm the cache with the old name.
        static::assertSame('Мельничук Ірина', $playerService->get($playerId)->fullName);

        $client->request(
            'POST',
            '/moderator/player-claims/' . $objects['player_claim_proposal_partial']->getId() . '/approve',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['applyFields' => ['lastName']], JSON_THROW_ON_ERROR),
        );

        static::assertResponseStatusCodeSame(200);
        static::assertSame('Мельник Ірина', $playerService->get($playerId)->fullName);

        // The change is kept with the claim it came from, the moderator and the time.
        $changes = static::getContainer()->get('doctrine')->getRepository(PlayerChange::class)
            ->findBy(['player' => $playerId]);
        static::assertCount(1, $changes);
        static::assertSame('lastName', $changes[0]->getField()->value);
        static::assertSame('Мельничук', $changes[0]->getOldValue());
        static::assertSame('Мельник', $changes[0]->getNewValue());
        static::assertSame($objects['player_claim_proposal_partial']->getId(), $changes[0]->getClaim()?->getId());
        static::assertSame($objects['user_admin']->getId(), $changes[0]->getModerator()?->getId());
        static::assertEqualsWithDelta(time(), $changes[0]->getCreatedAt()->getTimestamp(), 60);
    }

    public function testCreatingNewTownRefreshesCachedTownSuggestions(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $objects = self::loadFixtures([
            'Entity/base.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_new_town.yaml',
        ]);
        $client->loginUser($objects['user_admin']);

        $townRepository = static::getContainer()->get(TownRepository::class);

        // Warm the cache: the town does not exist yet.
        static::assertSame([], $townRepository->suggest('Зовсім Нове'));

        $client->request(
            'POST',
            '/moderator/player-claims/' . $objects['player_claim_new_with_town_name']->getId() . '/approve',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['townName' => 'Зовсім Нове Місто'], JSON_THROW_ON_ERROR),
        );

        static::assertResponseStatusCodeSame(200);
        $suggestions = $townRepository->suggest('Зовсім Нове');
        static::assertCount(1, $suggestions);
        static::assertSame('Зовсім Нове Місто', $suggestions[0]->name);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        $claimFixtures = ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims.yaml'];

        yield 'moderator approves existing player claim' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_pending']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
            },
        ];

        yield 'moderator approves new player claim and player is created' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_pending']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $user = $claim->getUser();
                static::assertNotNull($user->getPlayer());
                static::assertSame('Новий', $user->getPlayer()->getLastName());
            },
        ];

        yield 'moderator approves new player claim with new town' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => 'Бучанськ'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_pending']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertNotNull($player->getTown());
                static::assertSame('Бучанськ', $player->getTown()->getName());
            },
        ];

        yield 'hand-typed town with another apostrophe is the existing town' => [
            'fixtures' => [...$claimFixtures, 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'lastName' => "Лук\u{02BC}янов",
                    'townName' => "Кам\u{2019}янець-Подільський",
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_pending']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertSame("Лук'янов", $player?->getLastName());
                static::assertSame($objects['town_ascii_apostrophe']->getId(), $player->getTown()?->getId());
            },
        ];

        yield 'double approve returns 422' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static function (KernelBrowser $client, array $objects) {
                $id = $objects['player_claim_pending']->getId();
                $body = json_encode(['townName' => null], JSON_THROW_ON_ERROR);
                $client->request('POST', "/moderator/player-claims/$id/approve", [], [], ['CONTENT_TYPE' => 'application/json'], $body);
                $client->request('POST', "/moderator/player-claims/$id/approve", [], [], ['CONTENT_TYPE' => 'application/json'], $body);
            },
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'approve claim for user who already has player returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_user_has_player.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_user_has_player']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'approve claim for already taken player returns 422' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_conflict.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_already_taken']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        $duplicateFixtures = [
            'Entity/base.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_duplicate.yaml',
        ];

        yield 'new claim is linked to existing player and takes data from the claim' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null, 'playerId' => $objects['player_duplicate_free']->getId()], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $doctrine = static::getContainer()->get('doctrine');
                $claim = $doctrine->getRepository(PlayerClaim::class)->find($objects['player_claim_new_duplicate']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertSame($objects['player_duplicate_free']->getId(), $player->getId());
                static::assertSame($player->getId(), $claim->getPlayer()->getId());
                static::assertSame('Олегович', $player->getPatronymic());
                static::assertSame('Львів', $player->getTown()->getName());
                static::assertCount(1, $doctrine->getRepository(Player::class)->findBy(['lastName' => 'Дублікатенко']));
            },
        ];

        yield 'new claim linked to existing player uses patronymic and town edited by moderator' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(
                    [
                        'townName' => 'Київ',
                        'patronymic' => 'Петрович',
                        'playerId' => $objects['player_duplicate_free']->getId(),
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_duplicate']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertSame($objects['player_duplicate_free']->getId(), $player->getId());
                static::assertSame('Петрович', $player->getPatronymic());
                static::assertSame($objects['town_kyiv']->getId(), $player->getTown()->getId());
            },
        ];

        yield 'new claim without player id still creates a new player with edited patronymic' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null, 'patronymic' => 'Іванович'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $doctrine = static::getContainer()->get('doctrine');
                $claim = $doctrine->getRepository(PlayerClaim::class)->find($objects['player_claim_new_duplicate']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertNotSame($objects['player_duplicate_free']->getId(), $player->getId());
                static::assertSame('Іванович', $player->getPatronymic());
                static::assertCount(2, $doctrine->getRepository(Player::class)->findBy(['lastName' => 'Дублікатенко']));
            },
        ];

        $similarFixtures = [
            'Entity/base.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_similar.yaml',
        ];

        yield 'linking overwrites player names with the ones corrected by the moderator' => [
            'fixtures' => $similarFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_similar']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(
                    [
                        'playerId' => $objects['player_similar_free']->getId(),
                        'lastName' => 'Андрюхіна',
                        'firstName' => 'Сергійко',
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_similar']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertSame($objects['player_similar_free']->getId(), $player->getId());
                static::assertSame('Андрюхіна', $player->getLastName());
                static::assertSame('Сергійко', $player->getFirstName());
            },
        ];

        yield 'linking overwrites player names with the submitted ones when the moderator did not edit them' => [
            'fixtures' => $similarFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_similar']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['playerId' => $objects['player_similar_free']->getId()], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_similar']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertSame($objects['player_similar_free']->getId(), $player->getId());
                static::assertSame('Андрюхін', $player->getLastName());
                // The claim spelling wins, so a typo made by the user is not filtered out.
                static::assertSame('Сергї', $player->getFirstName());
            },
        ];

        yield 'linking to player who already has an account returns 422' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['playerId' => $objects['player_shevchenko']->getId()], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_duplicate']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
                static::assertNull($claim->getUser()->getPlayer());
            },
        ];

        yield 'linking to non-existent player returns 422' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['playerId' => 999999], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_duplicate']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'non-positive player id returns 422' => [
            'fixtures' => $duplicateFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['playerId' => 0], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        $noLocationFixtures = [
            'Entity/base.yaml',
            'Entity/countries_baltic.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_no_location.yaml',
        ];

        yield 'moderator corrects names and sets country and town missing in the claim' => [
            'fixtures' => $noLocationFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_no_location']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(
                    [
                        'lastName' => 'Андрюхін',
                        'firstName' => 'Сергій',
                        'patronymic' => 'Олексійович',
                        'countryId' => $objects['country_lithuania']->getId(),
                        'townName' => 'Вільнюс',
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_no_location']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertSame('Андрюхін', $player->getLastName());
                static::assertSame('Сергій', $player->getFirstName());
                static::assertSame('Олексійович', $player->getPatronymic());
                static::assertSame($objects['town_vilnius']->getId(), $player->getTown()->getId());
            },
        ];

        yield 'moderator creates a new town in the country chosen for a claim without location' => [
            'fixtures' => $noLocationFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_no_location']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(
                    ['countryId' => $objects['country_latvia']->getId(), 'townName' => 'Даугавпілс'],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_no_location']->getId());
                $player = $claim->getUser()->getPlayer();
                // Names that the moderator left untouched are kept as submitted.
                static::assertSame('Сергї', $player->getFirstName());
                static::assertSame('Даугавпілс', $player->getTown()->getName());
                static::assertSame('Латвія', $player->getTown()->getCountry()->getName());
            },
        ];

        yield 'town without any country returns 422 and keeps the claim pending' => [
            'fixtures' => $noLocationFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_no_location']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => 'Вільнюс'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_no_location']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
                static::assertNull($claim->getUser()->getPlayer());
            },
        ];

        yield 'unknown country id returns 422' => [
            'fixtures' => $noLocationFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_no_location']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['countryId' => 999999], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_no_location']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'changing country drops the town chosen by the user' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims.yaml',
            ],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['countryId' => $objects['country_lithuania']->getId()], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_pending']->getId());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                // The claim's own town (Kyiv) belongs to Ukraine, so it must not stay with a Lithuanian player.
                static::assertNull($player->getTown());
            },
        ];

        yield 'player id on a claim to an existing player returns 422' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['playerId' => $objects['player_shevchenko']->getId()], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_pending']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'regular user gets 403' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 403,
            'afterCallback' => static function () {
            },
        ];

        yield 'anonymous gets redirected' => [
            'fixtures' => $claimFixtures,
            'loginAs' => null,
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        $proposalFixtures = [
            'Entity/base.yaml',
            'Entity/countries_baltic.yaml',
            'Entity/tournaments.yaml',
            'Entity/users.yaml',
            'Entity/player_claims_proposal.yaml',
        ];
        /**
         * @param string $claimKey fixture key of the claim
         * @param callable(array<string, object>): array<string, mixed> $body request payload built from fixtures
         */
        $approve = static fn(string $claimKey, callable $body): callable => static fn(
            KernelBrowser $client,
            array $objects,
        ) => $client->request(
            'POST',
            '/moderator/player-claims/' . $objects[$claimKey]->getId() . '/approve',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body($objects), JSON_THROW_ON_ERROR),
        );
        $playerOf = static fn(string $playerKey, array $objects): Player => static::getContainer()
            ->get('doctrine')
            ->getRepository(Player::class)
            ->find($objects[$playerKey]->getId());

        $userPlayerOf = static fn(string $userKey, array $objects): ?Player => static::getContainer()
            ->get('doctrine')
            ->getRepository(User::class)
            ->find($objects[$userKey]->getId())
            ?->getPlayer();

        /**
         * @return list<array{string, ?string, ?string}> [field, old value, new value] of the recorded changes
         */
        $changesOf = static fn(string $playerKey, array $objects): array => array_map(
            static fn(PlayerChange $change): array => [
                $change->getField()->value,
                $change->getOldValue(),
                $change->getNewValue(),
            ],
            static::getContainer()->get('doctrine')->getRepository(PlayerChange::class)
                ->findBy(['player' => $objects[$playerKey]->getId()], ['id' => 'ASC']),
        );

        yield 'claim for an existing player applies every proposed value' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_all', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf, $userPlayerOf) {
                $player = $playerOf('player_proposal_all', $objects);
                static::assertSame('Адамс', $player->getLastName());
                static::assertSame('Тетяна', $player->getFirstName());
                static::assertSame('Адамівна', $player->getPatronymic());
                static::assertSame('Львів', $player->getTown()?->getName());
                static::assertSame($player->getId(), $userPlayerOf('user_proposal_all', $objects)?->getId());
            },
        ];

        yield 'claim for an existing player applies only the accepted fields' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_partial',
                static fn(array $objects): array => ['applyFields' => ['lastName']],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf, $userPlayerOf) {
                $player = $playerOf('player_proposal_partial', $objects);
                static::assertSame('Мельник', $player->getLastName());
                static::assertNull($player->getPatronymic());
                static::assertSame('Київ', $player->getTown()?->getName());
                static::assertSame($player->getId(), $userPlayerOf('user_proposal_partial', $objects)?->getId());
            },
        ];

        yield 'moderator edits and a typed town are applied to an existing player' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_edit',
                static fn(array $objects): array => [
                    'lastName' => 'Коваль',
                    'townName' => 'Бучанськ',
                    'countryId' => $objects['country_ukraine']->getId(),
                ],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $player = $playerOf('player_proposal_edit', $objects);
                static::assertSame('Коваль', $player->getLastName());
                static::assertSame('Бучанськ', $player->getTown()?->getName());
                static::assertSame('Україна', $player->getTown()->getCountry()->getName());
            },
        ];

        yield 'a typed town the moderator did not accept is not created' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_unused_town',
                static fn(array $objects): array => [
                    'townName' => 'Невикористане',
                    'countryId' => $objects['country_ukraine']->getId(),
                    'applyFields' => ['lastName'],
                ],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $player = $playerOf('player_proposal_unused_town', $objects);
                static::assertSame('Київ', $player->getTown()?->getName());
                static::assertNull(static::getContainer()->get(TownRepository::class)->findOneBy(['name' => 'Невикористане']));
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_proposal_unused_town']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
            },
        ];

        yield 'a new country without a town is rejected because the country would be lost' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_country_only',
                static fn(array $objects): array => ['countryId' => $objects['country_lithuania']->getId()],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_proposal_country_only']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
                static::assertSame('Київ', $playerOf('player_proposal_country_only', $objects)->getTown()?->getName());
            },
        ];

        yield 'claim without a first name does not overwrite the player with a stale copy' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_legacy', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf, $userPlayerOf) {
                $player = $playerOf('player_proposal_legacy', $objects);
                static::assertSame('Іваненко', $player->getLastName());
                static::assertSame('Київ', $player->getTown()?->getName());
                static::assertSame($player->getId(), $userPlayerOf('user_proposal_legacy', $objects)?->getId());
            },
        ];

        yield 'decision made on the current version of the player is applied' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_all',
                static fn(array $objects): array => [
                    'playerVersion' => $objects['player_proposal_all']->getUpdatedAt()->getTimestamp(),
                ],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertSame('Адамс', $playerOf('player_proposal_all', $objects)->getLastName());
            },
        ];

        yield 'decision made on an outdated version of the player is refused' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_all',
                static fn(array $objects): array => [
                    'playerVersion' => $objects['player_proposal_all']->getUpdatedAt()->getTimestamp() - 60,
                ],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) use ($playerOf, $changesOf) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_proposal_all']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
                static::assertSame('Адамус', $playerOf('player_proposal_all', $objects)->getLastName());
                static::assertSame([], $changesOf('player_proposal_all', $objects));
            },
        ];

        yield 'linking a new claim on an outdated version of the player is refused' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_duplicate.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_duplicate']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'playerId' => $objects['player_duplicate_free']->getId(),
                    'playerVersion' => $objects['player_duplicate_free']->getUpdatedAt()->getTimestamp() - 60,
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_duplicate']->getId());
                static::assertSame(PlayerClaimStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'a claim without a patronymic removes it from the player who has one' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_clear', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $player = $playerOf('player_proposal_clear', $objects);
                static::assertNull($player->getPatronymic());
                static::assertSame('Львів', $player->getTown()?->getName());
            },
        ];

        yield 'the patronymic stays when the moderator does not accept its removal' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_clear',
                static fn(array $objects): array => ['applyFields' => ['town']],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $player = $playerOf('player_proposal_clear', $objects);
                static::assertSame('Побатькович', $player->getPatronymic());
                static::assertSame('Львів', $player->getTown()?->getName());
            },
        ];

        yield 'an empty patronymic sent by the moderator removes the one proposed by the user' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_override',
                static fn(array $objects): array => ['patronymic' => ''],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertNull($playerOf('player_proposal_override', $objects)->getPatronymic());
            },
        ];

        yield 'a new claim linked by a moderator does not remove the patronymic of the player' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_merge',
                static fn(array $objects): array => ['playerId' => $objects['player_proposal_merge_target']->getId()],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertSame('Стара', $playerOf('player_proposal_merge_target', $objects)->getPatronymic());
            },
        ];

        yield 'a claim without a town removes the town of the player' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_no_town', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf, $userPlayerOf) {
                $player = $playerOf('player_proposal_no_town', $objects);
                static::assertNull($player->getTown());
                static::assertSame($player->getId(), $userPlayerOf('user_proposal_no_town', $objects)?->getId());
            },
        ];

        yield 'the town stays when the moderator does not accept its removal' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_no_town',
                static fn(array $objects): array => ['applyFields' => ['lastName']],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertSame('Київ', $playerOf('player_proposal_no_town', $objects)->getTown()?->getName());
            },
        ];

        yield 'an empty town sent by the moderator removes the town of the player' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_partial',
                static fn(array $objects): array => ['townName' => ''],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                $player = $playerOf('player_proposal_partial', $objects);
                static::assertNull($player->getTown());
                static::assertSame('Мельник', $player->getLastName());
            },
        ];

        yield 'a new claim linked by a moderator does not remove the town of the player' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_merge',
                static fn(array $objects): array => [
                    'playerId' => $objects['player_proposal_merge_target']->getId(),
                    'townName' => '',
                ],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertSame('Київ', $playerOf('player_proposal_merge_target', $objects)->getTown()?->getName());
            },
        ];

        yield 'every changed value is recorded with the previous one' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_all', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($changesOf) {
                static::assertSame(
                    [
                        ['lastName', 'Адамус', 'Адамс'],
                        ['patronymic', null, 'Адамівна'],
                        ['town', 'Київ', 'Львів'],
                    ],
                    $changesOf('player_proposal_all', $objects),
                );
            },
        ];

        yield 'removed values are recorded as well' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_clear', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($changesOf) {
                static::assertSame(
                    [
                        ['patronymic', 'Побатькович', null],
                        ['town', 'Київ', 'Львів'],
                    ],
                    $changesOf('player_proposal_clear', $objects),
                );
            },
        ];

        yield 'values the moderator did not accept are not recorded' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_partial',
                static fn(array $objects): array => ['applyFields' => ['patronymic']],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($changesOf) {
                static::assertSame([['patronymic', null, 'Петрівна']], $changesOf('player_proposal_partial', $objects));
            },
        ];

        yield 'a claim that changes nothing records nothing' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve('player_claim_proposal_legacy', static fn(array $objects): array => []),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) use ($changesOf) {
                static::assertSame([], $changesOf('player_proposal_legacy', $objects));
            },
        ];

        yield 'unknown field in applyFields returns 422' => [
            'fixtures' => $proposalFixtures,
            'loginAs' => 'user_admin',
            'action' => $approve(
                'player_claim_proposal_all',
                static fn(array $objects): array => ['applyFields' => ['email']],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (array $objects) use ($playerOf) {
                static::assertSame('Адамус', $playerOf('player_proposal_all', $objects)->getLastName());
            },
        ];

        yield 'approve throwable returns 500' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_pending']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(PlayerClaimService::class);
                $stub->method('approve')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(PlayerClaimService::class, $stub);
            },
        ];

        yield 'approve new player claim creates new town when town does not exist' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_new_town.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_with_town_name']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_with_town_name']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertSame('Нещадименко', $player->getLastName());
                static::assertNotNull($player->getTown());
                static::assertSame('Нове Місто', $player->getTown()->getName());
                static::assertSame('Україна', $player->getTown()->getCountry()->getName());
            },
        ];

        yield 'approve new player claim with explicit town name override creates new town' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_new_town.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_with_town_name']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => 'Зовсім Нове Місто'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_with_town_name']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertNotNull($player->getTown());
                static::assertSame('Зовсім Нове Місто', $player->getTown()->getName());
            },
        ];

        yield 'approve new player claim with existing town name uses existing town' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_new_town.yaml'],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_with_town_name']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => 'Київ'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_with_town_name']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertNotNull($player->getTown());
                static::assertSame('Київ', $player->getTown()->getName());
                static::assertSame($objects['town_kyiv']->getId(), $player->getTown()->getId());
            },
        ];

        yield 'approve new player claim creates town in the selected foreign country' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_foreign_country.yaml',
            ],
            'loginAs' => 'user_admin',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/moderator/player-claims/' . $objects['player_claim_new_with_foreign_country']->getId() . '/approve',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['townName' => null], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (array $objects) {
                $claim = static::getContainer()->get('doctrine')->getRepository(PlayerClaim::class)
                    ->find($objects['player_claim_new_with_foreign_country']->getId());
                static::assertSame(PlayerClaimStatus::Approved, $claim->getStatus());
                $player = $claim->getUser()->getPlayer();
                static::assertNotNull($player);
                static::assertNotNull($player->getTown());
                static::assertSame('Вільнюс', $player->getTown()->getName());
                // The new town is created within the country chosen from the directory.
                static::assertSame('Литва', $player->getTown()->getCountry()->getName());
            },
        ];
    }
}
