<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\My\Tournament\Document;

use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentDocument;
use App\Classic\Entity\TournamentDocumentDownload;
use App\Classic\Enum\TournamentStatus;
use App\Common\Entity\Player;
use App\Tests\FixturesTrait;
use DateTimeImmutable;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class DeleteDocumentControllerTest extends WebTestCase
{
    use DocumentTestTrait;
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/users.yaml',
        'Entity/my_tournaments.yaml',
    ];

    /**
     * @param list<string> $fixtures
     * @throws JsonException
     */
    #[DataProvider('dataProvider')]
    public function testDeleteDocument(
        array $fixtures,
        string $uploadAs,
        string $deleteAs,
        callable $getTournamentId,
        int $expectedStatus,
        callable $afterCallback,
        ?callable $beforeDelete = null,
        string $visibility = 'closed',
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        $tournamentId = $getTournamentId($objects);
        $documentId = self::uploadDocumentAs($client, $objects, $uploadAs, $tournamentId, $visibility);

        if ($beforeDelete !== null) {
            $beforeDelete($tournamentId);
        }

        $client->loginUser($objects[$deleteAs]);
        $client->request('DELETE', '/my/tournaments/documents/' . $documentId);

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client, $documentId);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'delete success' => [
            'fixtures' => self::FIXTURES,
            'uploadAs' => 'user_creator',
            'deleteAs' => 'user_creator',
            'getTournamentId' => static fn(array $objects) => $objects['tournament_draft']->getId(),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, int $documentId) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($json['success']);

                $document = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentDocument::class)
                    ->find($documentId);
                static::assertNull($document);
            },
        ];

        yield 'delete denied for non-organizer' => [
            'fixtures' => self::FIXTURES,
            'uploadAs' => 'user_creator',
            'deleteAs' => 'user_with_player',
            'getTournamentId' => static fn(array $objects) => $objects['tournament_draft']->getId(),
            'expectedStatus' => 404,
            'afterCallback' => static function (KernelBrowser $client, int $documentId) {
                $document = static::getContainer()->get('doctrine')
                    ->getRepository(TournamentDocument::class)
                    ->find($documentId);
                static::assertNotNull($document);
            },
        ];

        yield 'delete denied for started tournament' => [
            'fixtures' => self::FIXTURES,
            'uploadAs' => 'user_creator',
            'deleteAs' => 'user_creator',
            'getTournamentId' => static fn(array $objects) => $objects['tournament_draft']->getId(),
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame('tournament.document.error.started', $json['error']);
            },
            'beforeDelete' => static function (int $tournamentId): void {
                $em = static::getContainer()->get('doctrine.orm.entity_manager');
                $tournament = $em->getRepository(Tournament::class)->find($tournamentId);
                $tournament->setStatus(TournamentStatus::Published);
                $tournament->setStartedAt(new DateTimeImmutable('-1 day'));
                $em->flush();
            },
        ];

        yield 'delete open document allowed for started tournament' => [
            'fixtures' => self::FIXTURES,
            'uploadAs' => 'user_creator',
            'deleteAs' => 'user_creator',
            'getTournamentId' => static fn(array $objects) => $objects['tournament_draft']->getId(),
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, int $documentId) {
                static::assertNull(
                    static::getContainer()->get('doctrine')
                        ->getRepository(TournamentDocument::class)
                        ->find($documentId),
                );
            },
            'beforeDelete' => static function (int $tournamentId): void {
                $em = static::getContainer()->get('doctrine.orm.entity_manager');
                $tournament = $em->getRepository(Tournament::class)->find($tournamentId);
                $tournament->setStatus(TournamentStatus::Published);
                $tournament->setStartedAt(new DateTimeImmutable('-1 day'));
                $em->flush();
            },
            'visibility' => 'open',
        ];
    }

    /**
     * @throws JsonException
     */
    public function testDeleteKeepsAuditRecords(): void
    {
        $client = static::createClient();
        $objects = self::loadFixtures(self::FIXTURES);

        $tournamentId = $objects['tournament_draft']->getId();
        $documentId = self::uploadDocumentAs($client, $objects, 'user_creator', $tournamentId);

        // Create an audit record for this document directly.
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $document = $em->getRepository(TournamentDocument::class)->find($documentId);
        $player = $em->getRepository(Player::class)->find($objects['player_franko']->getId());
        $download = new TournamentDocumentDownload();
        $download->setTournament($document->getTournament());
        $download->setDocument($document);
        $download->setPlayer($player);
        $em->persist($download);
        $em->flush();

        $client->loginUser($objects['user_creator']);
        $client->request('DELETE', '/my/tournaments/documents/' . $documentId);

        static::assertResponseStatusCodeSame(200);

        // The document is gone, but it is still known who downloaded it.
        static::assertNull(
            static::getContainer()->get('doctrine')
                ->getRepository(TournamentDocument::class)
                ->find($documentId),
        );
        $downloads = static::getContainer()->get('doctrine')
            ->getRepository(TournamentDocumentDownload::class)
            ->findAll();
        static::assertCount(1, $downloads);
        static::assertNull($downloads[0]->getDocument());
        static::assertSame($tournamentId, $downloads[0]->getTournament()->getId());
        static::assertSame($player->getId(), $downloads[0]->getPlayer()->getId());
    }

    /**
     * @param array<string, object> $objects
     * @throws JsonException
     */
    private static function uploadDocumentAs(
        KernelBrowser $client,
        array $objects,
        string $userKey,
        int $tournamentId,
        string $visibility = 'closed',
    ): int {
        $client->loginUser($objects[$userKey]);
        $client->request(
            'POST',
            '/my/tournaments/' . $tournamentId . '/documents',
            ['visibility' => $visibility],
            ['file' => self::createTestPdf()],
        );

        $json = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $json['document']['id'];
    }
}
