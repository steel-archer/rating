<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\My\Tournament;

use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentDocumentDownload;
use App\Classic\Entity\TournamentModerationClaim;
use App\Classic\Enum\TournamentDocumentVisibility;
use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentModerationStatus;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Entity\TournamentOfficial;
use App\Classic\Enum\TournamentOfficialRole;
use App\Classic\Enum\TournamentStatus;
use App\Classic\Service\TournamentManagementService;
use App\Classic\Service\TournamentModerationService;
use App\Common\Entity\Player;
use App\Tests\TestCase\Classic\Controller\My\Tournament\Document\DocumentTestTrait;
use App\Tests\FixturesTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class TournamentControllerTest extends WebTestCase
{
    use DocumentTestTrait;
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testTournament(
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
        $afterCallback($client, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        $fixtures = [
            'Entity/base.yaml',
            'Entity/users.yaml',
            'Entity/my_tournaments.yaml',
        ];
        $fixturesStarted = [
            'Entity/base.yaml',
            'Entity/users.yaml',
            'Entity/my_tournaments_started.yaml',
        ];

        yield 'list requires login' => [
            'fixtures' => $fixtures,
            'loginAs' => null,
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments'),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'list requires player' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments'),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'list shows tournaments' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments'),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertGreaterThanOrEqual(2, $client->getCrawler()->filter('table tbody tr')->count());
            },
        ];

        yield 'list shows tournaments to co-organizer who did not create them' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_player',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments'),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                // user_player (Kotsubynsky) created none, but co-organizes two tournaments.
                static::assertCount(2, $client->getCrawler()->filter('table tbody tr'));
            },
        ];

        yield 'co-organizer may open edit page' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request('GET', '/my/tournaments/' . $objects['tournament_approved']->getId() . '/edit'),
            'expectedStatus' => 200,
            'afterCallback' => static function () {
            },
        ];

        yield 'co-organizer may delete a draft tournament (variant B: equal rights)' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Схвалений турнір']);
                static::assertNull($tournament);
            },
        ];

        yield 'create form shown' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments/new'),
            'expectedStatus' => 200,
            'afterCallback' => static function () {
            },
        ];

        yield 'create form denied without player' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments/new'),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'create tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Новий тестовий турнір'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Новий тестовий турнір']);
                static::assertNotNull($tournament);
                static::assertSame(TournamentStatus::Draft, $tournament->getStatus());
                static::assertSame(TournamentFormat::Distributed, $tournament->getFormat());
            },
        ];

        yield 'store denied without player' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_regular',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'test'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'test']);
                static::assertNull($tournament);
            },
        ];

        yield 'edit page shown to owner' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request('GET', '/my/tournaments/' . $objects['tournament_draft']->getId() . '/edit'),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $crawler = $client->getCrawler();
                // Closed and open documents are managed in two separate blocks.
                static::assertCount(1, $crawler->filter('[data-document-block][data-visibility="closed"]'));
                static::assertCount(1, $crawler->filter('[data-document-block][data-visibility="open"]'));
            },
        ];

        yield 'edit page denied for other user' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request('GET', '/my/tournaments/' . $objects['tournament_draft']->getId() . '/edit'),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'update tournament via JSON' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Оновлена назва',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($json['success']);
            },
        ];

        yield 'update adds an existing player as editor' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [['id' => $objects['player_shevchenko']->getId()]],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $official = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findOneBy([
                        'tournament' => $objects['tournament_draft']->getId(),
                        'player' => $objects['player_shevchenko']->getId(),
                        'role' => TournamentOfficialRole::Editor,
                    ]);
                static::assertNotNull($official);
            },
        ];

        yield 'update creates a brand new player as game jury (no town)' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [[
                        'id' => null,
                        'lastName' => 'Новосуддя',
                        'firstName' => 'Петро',
                        'patronymic' => 'Іванович',
                        'townId' => null,
                        'townName' => null,
                        'countryId' => null,
                    ]],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['lastName' => 'Новосуддя', 'firstName' => 'Петро']);
                static::assertNotNull($player);
                static::assertSame('Іванович', $player->getPatronymic());
                static::assertNull($player->getTown());
                static::assertFalse($player->hasUser());

                $official = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findOneBy([
                        'tournament' => $objects['tournament_draft']->getId(),
                        'player' => $player->getId(),
                        'role' => TournamentOfficialRole::GameJury,
                    ]);
                static::assertNotNull($official);
            },
        ];

        yield 'update creates a brand new player with a town picked by id' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [[
                        'id' => null,
                        'lastName' => 'Апеляційний',
                        'firstName' => 'Юрій',
                        'patronymic' => null,
                        'townId' => $objects['town_kyiv']->getId(),
                        'townName' => null,
                        'countryId' => $objects['country_ukraine']->getId(),
                    ]],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['lastName' => 'Апеляційний', 'firstName' => 'Юрій']);
                static::assertNotNull($player);
                static::assertNull($player->getPatronymic());
                static::assertNotNull($player->getTown());
                static::assertSame($objects['town_kyiv']->getId(), $player->getTown()->getId());

                $official = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findOneBy([
                        'tournament' => $objects['tournament_draft']->getId(),
                        'player' => $player->getId(),
                        'role' => TournamentOfficialRole::AppealJury,
                    ]);
                static::assertNotNull($official);
            },
        ];

        yield 'update creates a brand new player with a town typed by hand' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [[
                        'id' => null,
                        'lastName' => 'Полтавець',
                        'firstName' => 'Остап',
                        'patronymic' => null,
                        'townId' => null,
                        'townName' => 'Полтава',
                        'countryId' => $objects['country_ukraine']->getId(),
                    ]],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['lastName' => 'Полтавець', 'firstName' => 'Остап']);
                static::assertNotNull($player);
                static::assertNotNull($player->getTown());
                static::assertSame('Полтава', $player->getTown()->getName());
                static::assertSame($objects['country_ukraine']->getId(), $player->getTown()->getCountry()->getId());

                $official = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findOneBy([
                        'tournament' => $objects['tournament_draft']->getId(),
                        'player' => $player->getId(),
                        'role' => TournamentOfficialRole::Editor,
                    ]);
                static::assertNotNull($official);
            },
        ];

        yield 'hand-typed town of an official with another apostrophe is the existing town' => [
            'fixtures' => [...$fixtures, 'Entity/apostrophes.yaml'],
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [[
                        'id' => null,
                        'lastName' => "Знам\u{02BC}янський",
                        'firstName' => 'Остап',
                        'patronymic' => null,
                        'townId' => null,
                        'townName' => "Кам\u{2019}янець-Подільський",
                        'countryId' => $objects['country_ukraine']->getId(),
                    ]],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['lastName' => "Знам'янський"]);
                static::assertSame($objects['town_ascii_apostrophe']->getId(), $player?->getTown()?->getId());
            },
        ];

        yield 'update rejects a new player without last name' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [[
                        'id' => null,
                        'lastName' => '',
                        'firstName' => 'Петро',
                        'patronymic' => null,
                        'townId' => null,
                        'townName' => null,
                        'countryId' => null,
                    ]],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertStringContainsString('last_name_required', $body['error']);

                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['firstName' => 'Петро']);
                static::assertNull($player);
            },
        ];

        yield 'update rejects a new player with a town but no country' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [[
                        'id' => null,
                        'lastName' => 'Безкраїни',
                        'firstName' => 'Олег',
                        'patronymic' => null,
                        'townId' => null,
                        'townName' => 'Полтава',
                        'countryId' => null,
                    ]],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $player = static::getContainer()->get('doctrine')
                    ->getRepository(Player::class)
                    ->findOneBy(['lastName' => 'Безкраїни']);
                static::assertNull($player);
            },
        ];

        yield 'update removes officials no longer in the list but keeps the creator' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Схвалений турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'resultsHiddenUntil' => (new DateTime('+32 days'))->format('Y-m-d'),
                    'registrationDeadline' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'detailsHiddenUntil' => (new DateTime('+33 days'))->format('Y-m-d'),
                    'submissionDeadline' => (new DateTime('+32 days'))->format('Y-m-d'),
                    'appealDeadline' => (new DateTime('+34 days'))->format('Y-m-d'),
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [12, 12, 12],
                    'difficulty' => 3.5,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $repository = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class);

                // The game jury (Lesya) is dropped.
                static::assertNull($repository->findOneBy([
                    'tournament' => $objects['tournament_approved']->getId(),
                    'player' => $objects['player_lesya']->getId(),
                    'role' => TournamentOfficialRole::GameJury,
                ]));

                // The creator stays an organizer even though organizers were sent empty.
                static::assertNotNull($repository->findOneBy([
                    'tournament' => $objects['tournament_approved']->getId(),
                    'player' => $objects['player_franko']->getId(),
                    'role' => TournamentOfficialRole::Organizer,
                ]));
            },
        ];

        yield 'update denied for other user' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Hack', 'startedAt' => null, 'endedAt' => null, 'toursCount' => null, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertSame('Мій чернетковий турнір', $tournament->getName());
            },
        ];

        yield 'update non-existent tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments/999999',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Hack', 'startedAt' => null, 'endedAt' => null, 'toursCount' => null, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'edit non-existent tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request('GET', '/my/tournaments/999999/edit'),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'started tournament updates only discussion link, other fields frozen' => [
            'fixtures' => $fixturesStarted,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_started']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Спроба перейменування', 'startedAt' => null, 'endedAt' => null, 'toursCount' => 99, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'discussionLink' => 'https://example.com/started-discussion', 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_started']->getId());
                // The discussion link is updated.
                static::assertSame('https://example.com/started-discussion', $tournament->getDiscussionLink());
                // Every other field stays frozen.
                static::assertSame('Турнір що почався', $tournament->getName());
                static::assertSame(3, $tournament->getToursCount());
            },
        ];

        yield 'archived centralized tournament updates only discussion link, other fields frozen' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml', 'Entity/my_tournaments_archived.yaml'],
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_archived']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Спроба перейменування', 'startedAt' => null, 'endedAt' => null, 'toursCount' => 99, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'discussionLink' => 'https://example.com/archived-discussion', 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_archived']->getId());
                static::assertSame('https://example.com/archived-discussion', $tournament->getDiscussionLink());
                static::assertSame('Архівний очний турнір', $tournament->getName());
                static::assertSame(3, $tournament->getToursCount());
                static::assertNotNull($tournament->getSubmissionDeadline());
                static::assertFalse($tournament->isSubmissionOpen());
            },
        ];
        yield 'started tournament rejects invalid discussion link' => [
            'fixtures' => $fixturesStarted,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_started']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Турнір що почався', 'startedAt' => null, 'endedAt' => null, 'toursCount' => null, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'discussionLink' => 'not-a-valid-url', 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.error.invalid_discussion_link', $json['error']);
            },
        ];

        yield 'rename denied for published tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_published']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Нова назва опублікованого',
                    'startedAt' => (new DateTime('+60 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+61 days'))->format('Y-m-d'),
                    'resultsHiddenUntil' => (new DateTime('+62 days'))->format('Y-m-d'),
                    'registrationDeadline' => (new DateTime('+61 days'))->format('Y-m-d'),
                    'detailsHiddenUntil' => (new DateTime('+63 days'))->format('Y-m-d'),
                    'submissionDeadline' => (new DateTime('+62 days'))->format('Y-m-d'),
                    'appealDeadline' => (new DateTime('+64 days'))->format('Y-m-d'),
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [12, 12, 12],
                    'difficulty' => 4.0,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.error.cannot_rename_published', $body['error']);

                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_published']->getId());
                static::assertSame('Опублікований турнір', $tournament->getName());
                static::assertSame(TournamentStatus::Published, $tournament->getStatus());
            },
        ];

        yield 'edit allowed for published tournament without rename' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_published']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Опублікований турнір',
                    'startedAt' => (new DateTime('+60 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+61 days'))->format('Y-m-d'),
                    'resultsHiddenUntil' => (new DateTime('+62 days'))->format('Y-m-d'),
                    'registrationDeadline' => (new DateTime('+61 days'))->format('Y-m-d'),
                    'detailsHiddenUntil' => (new DateTime('+63 days'))->format('Y-m-d'),
                    'submissionDeadline' => (new DateTime('+62 days'))->format('Y-m-d'),
                    'appealDeadline' => (new DateTime('+64 days'))->format('Y-m-d'),
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [12, 12, 12],
                    'difficulty' => 6.0,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($json['success']);

                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_published']->getId());
                static::assertSame(TournamentStatus::Published, $tournament->getStatus());
                static::assertSame(6.0, $tournament->getDifficulty());

                $claim = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentModerationClaim::class)
                    ->findOneBy(['tournament' => $objects['tournament_published']->getId()]);
                static::assertNotNull($claim);
                static::assertSame(TournamentModerationStatus::Approved, $claim->getStatus());
            },
        ];

        yield 'submit for moderation' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $claim = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentModerationClaim::class)
                    ->findOneBy(['tournament' => $objects['tournament_draft']->getId()]);
                static::assertNotNull($claim);
                static::assertSame(TournamentModerationStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'submit denied for other user' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $claim = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentModerationClaim::class)
                    ->findOneBy(['tournament' => $objects['tournament_draft']->getId()]);
                static::assertNull($claim);
            },
        ];

        yield 'submit already approved tournament returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'submit published tournament fails' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_published']->getId() . '/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'submit non-existent tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments/999999/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'publish approved tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_approved']->getId());
                static::assertSame(TournamentStatus::Published, $tournament->getStatus());
            },
        ];

        yield 'publish already published tournament returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_published']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'publish fails without approval' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertSame(TournamentStatus::Draft, $tournament->getStatus());
            },
        ];

        yield 'publish non-existent tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments/999999/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function () {
            },
        ];

        yield 'publish fails with invalid dates' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/users.yaml',
                'Entity/my_tournaments_invalid_dates.yaml',
            ],
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_invalid_dates']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.error.results_hidden_before_end', $json['error']);
                static::assertContains('tournament.error.registration_after_end', $json['error']);
                static::assertContains('tournament.error.details_hidden_before_results', $json['error']);
                static::assertContains('tournament.error.submission_before_end', $json['error']);
            },
        ];

        yield 'publish denied for other user' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_approved']->getId());
                static::assertSame(TournamentStatus::Draft, $tournament->getStatus());
            },
        ];

        yield 'delete draft tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Мій чернетковий турнір']);
                static::assertNull($tournament);
            },
        ];

        yield 'delete draft tournament with documents' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static function (KernelBrowser $client, array $objects) {
                // Upload a document first
                $client->request(
                    'POST',
                    '/my/tournaments/' . $objects['tournament_draft']->getId() . '/documents',
                    [],
                    ['file' => self::createTestPdf()],
                );
                // The log of a deleted file must not block the deletion either
                $em = static::getContainer()->get('doctrine')->getManager();
                $download = new TournamentDocumentDownload();
                $download->setTournament($em->find(Tournament::class, $objects['tournament_draft']->getId()));
                $download->setPlayer($em->find(Player::class, $objects['player_franko']->getId()));
                $em->persist($download);
                $em->flush();
                // Then delete the tournament
                $client->request(
                    'POST',
                    '/my/tournaments/' . $objects['tournament_draft']->getId() . '/delete',
                    [],
                    [],
                    ['CONTENT_TYPE' => 'application/json'],
                );
            },
            'expectedStatus' => 200,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Мій чернетковий турнір']);
                static::assertNull($tournament);
            },
        ];

        yield 'delete draft tournament with claim' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Схвалений турнір']);
                static::assertNull($tournament);
            },
        ];

        yield 'delete published tournament fails' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_published']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_published']->getId());
                static::assertNotNull($tournament);
            },
        ];

        yield 'delete denied for other user' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_with_player',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 404,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertNotNull($tournament);
            },
        ];

        yield 'edit page warns about downloading the package, not an open document' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static function (KernelBrowser $client, array $objects) {
                $tournamentId = $objects['tournament_published']->getId();
                self::createDocumentDirectly($tournamentId);
                self::createDocumentDirectly($tournamentId, TournamentDocumentVisibility::Open);
                $client->request('GET', '/my/tournaments/' . $tournamentId . '/edit');
            },
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $crawler = $client->getCrawler();
                static::assertCount(1, $crawler->filter('[data-visibility="closed"] a.package-link'));
                static::assertCount(1, $crawler->filter('[data-visibility="open"] a.document-link[data-turbo="false"]'));
                static::assertCount(0, $crawler->filter('[data-visibility="open"] a.package-link'));
            },
        ];

        yield 'no delete button for published tournament' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request('GET', '/my/tournaments/' . $objects['tournament_published']->getId() . '/edit'),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertCount(0, $client->getCrawler()->filter('[data-tournament-delete]'));
            },
        ];

        yield 'update with name change triggers moderation reset' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Змінена назва',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'toursCount' => 3,
                    'questionsPerTour' => 12, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => 3.5,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_approved']->getId());
                static::assertSame(TournamentStatus::Draft, $tournament->getStatus());
                $claim = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentModerationClaim::class)
                    ->findOneBy(['tournament' => $objects['tournament_approved']->getId()]);
                static::assertSame(TournamentModerationStatus::Pending, $claim->getStatus());
            },
        ];

        yield 'update with uniform questionsPerTour saves map' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 3,
                    'questionsPerTour' => 12,
                    'customQuestionsPerTour' => false,
                    'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertSame([12, 12, 12], $tournament->getQuestionsPerTourMap());
                static::assertSame(36, $tournament->getTotalQuestions());
            },
        ];

        yield 'update with custom questionsPerTourMap saves different values per tour' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [15, 10, 11],
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertSame([15, 10, 11], $tournament->getQuestionsPerTourMap());
                static::assertSame(36, $tournament->getTotalQuestions());
            },
        ];

        yield 'update with questionsPerTourMap value exceeding 50 returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 2,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [51, 10],
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with questionsPerTourMap value less than 1 returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 2,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [0, 10],
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with questionsPerTourMap length mismatch returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [12, 10],
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.error.questions_map_length_mismatch', $json['error']);
            },
        ];

        yield 'update with uniform questionsPerTour exceeding 50 returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 3,
                    'questionsPerTour' => 51,
                    'customQuestionsPerTour' => false,
                    'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with dates in past returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Мій чернетковий турнір', 'startedAt' => '2020-01-01', 'endedAt' => '2020-01-02', 'toursCount' => null, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with end before start returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+60 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with resultsHiddenUntil before endedAt returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'resultsHiddenUntil' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with registrationDeadline before startedAt returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'registrationDeadline' => (new DateTime('+29 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with registrationDeadline after endedAt returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'registrationDeadline' => (new DateTime('+32 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with detailsHiddenUntil before resultsHiddenUntil returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'resultsHiddenUntil' => (new DateTime('+33 days'))->format('Y-m-d'),
                    'detailsHiddenUntil' => (new DateTime('+32 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with submissionDeadline before endedAt returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'endedAt' => (new DateTime('+31 days'))->format('Y-m-d'),
                    'submissionDeadline' => (new DateTime('+30 days'))->format('Y-m-d'),
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function () {
            },
        ];

        yield 'update with valid discussion link saves it' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'discussionLink' => 'https://example.com/discussion',
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertSame('https://example.com/discussion', $tournament->getDiscussionLink());
            },
        ];

        yield 'update with null discussion link clears it' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'discussionLink' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_draft']->getId());
                static::assertNull($tournament->getDiscussionLink());
            },
        ];

        yield 'update with non-http discussion link scheme returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'discussionLink' => 'javascript:alert(1)',
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.error.invalid_discussion_link', $json['error']);
            },
        ];

        yield 'update with invalid discussion link returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'discussionLink' => 'not-a-valid-url',
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.error.invalid_discussion_link', $json['error']);
            },
        ];

        yield 'create adds creator as organizer' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Турнір з оргом'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Турнір з оргом']);
                $officials = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findBy(['tournament' => $tournament]);
                static::assertCount(1, $officials);
                static::assertSame(TournamentOfficialRole::Organizer, $officials[0]->getRole());
            },
        ];

        yield 'store throwable returns 500' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Throwable'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('common.error', $json['error']);
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentManagementService::class);
                $stub->method('create')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(TournamentManagementService::class, $stub);
            },
        ];

        yield 'submit throwable returns 500' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/submit',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentModerationService::class);
                $stub->method('submitForModeration')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(TournamentModerationService::class, $stub);
            },
        ];

        yield 'publish throwable returns 500' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_approved']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentManagementService::class);
                $stub->method('publish')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(TournamentManagementService::class, $stub);
            },
        ];

        yield 'delete throwable returns 500' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId() . '/delete',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentManagementService::class);
                $stub->method('delete')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(TournamentManagementService::class, $stub);
            },
        ];

        yield 'update throwable returns 500' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'x', 'startedAt' => null, 'endedAt' => null, 'toursCount' => null, 'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null, 'difficulty' => null, 'organizers' => [], 'editors' => [], 'gameJury' => [], 'appealJury' => []], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 500,
            'afterCallback' => static function () {
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(TournamentManagementService::class);
                $stub->method('update')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(TournamentManagementService::class, $stub);
            },
        ];

        yield 'update with new officials adds them' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [['id' => $objects['player_franko']->getId()]],
                    'editors' => [['id' => $objects['player_shevchenko']->getId()]],
                    'gameJury' => [['id' => $objects['player_lesya']->getId()]],
                    'appealJury' => [['id' => $objects['player_franko']->getId()]],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $officials = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findBy(['tournament' => $objects['tournament_draft']->getId()]);
                static::assertCount(4, $officials);
            },
        ];

        yield 'update with non-existent player id ignores it' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => null,
                    'questionsPerTour' => null, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => null,
                    'organizers' => [['id' => $objects['player_franko']->getId()], ['id' => 999999]],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $officials = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentOfficial::class)
                    ->findBy(['tournament' => $objects['tournament_draft']->getId()]);
                static::assertCount(1, $officials);
            },
        ];

        yield 'create tournament with centralized format' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Фестиваль ЩДК', 'format' => 'centralized', 'onlineMode' => 'offline'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Фестиваль ЩДК']);
                static::assertNotNull($tournament);
                static::assertSame(TournamentFormat::Centralized, $tournament->getFormat());
            },
        ];

        yield 'create tournament with distributed format' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Синхрон ЛУК', 'format' => 'distributed'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Синхрон ЛУК']);
                static::assertNotNull($tournament);
                static::assertSame(TournamentFormat::Distributed, $tournament->getFormat());
            },
        ];

        yield 'create centralized with mixed online mode fails' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Невалідний', 'format' => 'centralized', 'onlineMode' => 'mixed'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.error.centralized_cannot_be_mixed', $json['error']);
            },
        ];

        yield 'create centralized with online mode succeeds' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client) => $client->request(
                'POST',
                '/my/tournaments',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['name' => 'Major онлайн', 'format' => 'centralized', 'onlineMode' => 'online'], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 201,
            'afterCallback' => static function () {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->findOneBy(['name' => 'Major онлайн']);
                static::assertNotNull($tournament);
                static::assertSame(TournamentFormat::Centralized, $tournament->getFormat());
                static::assertSame(TournamentOnlineMode::Online, $tournament->getOnlineMode());
            },
        ];

        yield 'centralized tournament allows dates in past' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_centralized']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Централізований турнір',
                    'startedAt' => '2024-05-01',
                    'endedAt' => '2024-05-02',
                    'toursCount' => 4,
                    'questionsPerTour' => 12, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => 5.0,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($json['success']);
            },
        ];

        yield 'centralized tournament publish without deadlines succeeds' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_centralized']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, array $objects) {
                $tournament = static::getContainer()->get('doctrine')
                    ->getRepository(Tournament::class)
                    ->find($objects['tournament_centralized']->getId());
                static::assertSame(TournamentStatus::Published, $tournament->getStatus());
            },
        ];

        yield 'centralized tournament still requires end after start' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_centralized']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Централізований турнір',
                    'startedAt' => '2024-05-05',
                    'endedAt' => '2024-05-01',
                    'toursCount' => 4,
                    'questionsPerTour' => 12, 'customQuestionsPerTour' => false, 'questionsPerTourMap' => null,
                    'difficulty' => 5.0,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.error.end_before_start', $json['error']);
            },
        ];

        yield 'format cannot be changed after creation' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request('GET', '/my/tournaments/' . $objects['tournament_centralized']->getId() . '/edit'),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $crawler = $client->getCrawler();
                // Format is displayed as badge, not as editable input
                static::assertCount(0, $crawler->filter('input[name="format"]'));
                static::assertCount(0, $crawler->filter('select[name="format"]'));
            },
        ];

        // --- Additional TournamentValidator coverage ---

        $fixturesMoreInvalid = [
            'Entity/base.yaml',
            'Entity/my_tournaments_more_invalid.yaml',
        ];

        yield 'publish fails with appealDeadline before submissionDeadline' => [
            'fixtures' => $fixturesMoreInvalid,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_appeal_before_submission']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.error.appeal_deadline_before_submission', $json['error']);
            },
        ];

        yield 'publish fails without required deadline fields' => [
            'fixtures' => $fixturesMoreInvalid,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_missing_fields']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.publish_error.no_results_hidden_until', $json['error']);
                static::assertContains('tournament.publish_error.no_registration_deadline', $json['error']);
                static::assertContains('tournament.publish_error.no_details_hidden_until', $json['error']);
                static::assertContains('tournament.publish_error.no_submission_deadline', $json['error']);
                static::assertContains('tournament.publish_error.no_appeal_deadline', $json['error']);
            },
        ];

        yield 'publish fails with questionsPerTourMap length mismatch' => [
            'fixtures' => $fixturesMoreInvalid,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_map_mismatch']->getId() . '/publish',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.publish_error.questions_map_mismatch', $json['error']);
            },
        ];

        yield 'update with customQuestionsPerTour map length mismatch returns 422' => [
            'fixtures' => $fixtures,
            'loginAs' => 'user_creator',
            'action' => static fn(KernelBrowser $client, array $objects) => $client->request(
                'POST',
                '/my/tournaments/' . $objects['tournament_draft']->getId(),
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    'name' => 'Мій чернетковий турнір',
                    'startedAt' => null,
                    'endedAt' => null,
                    'toursCount' => 3,
                    'questionsPerTour' => null,
                    'customQuestionsPerTour' => true,
                    'questionsPerTourMap' => [12, 12],
                    'difficulty' => null,
                    'organizers' => [],
                    'editors' => [],
                    'gameJury' => [],
                    'appealJury' => [],
                ], JSON_THROW_ON_ERROR),
            ),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('tournament.error.questions_map_length_mismatch', $json['error']);
            },
        ];
    }
}
