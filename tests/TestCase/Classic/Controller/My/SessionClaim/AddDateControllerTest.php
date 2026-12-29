<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\My\SessionClaim;

use App\Classic\Entity\TournamentSession;
use App\Classic\Service\SessionClaimService;
use App\Tests\FixturesTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AddDateControllerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/session_claims_without_date.yaml',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('dataProvider')]
    public function testAddDate(
        ?string $loginAs,
        string $session,
        array $payload,
        int $expectedStatus,
        callable $afterCallback,
        ?callable $mockSetup = null,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures(self::FIXTURES);
        $sessionId = $objects[$session]->getId();

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        if ($mockSetup !== null) {
            $mockSetup($this, $client);
        }

        $client->request(
            'POST',
            '/my/session-claims/' . $sessionId . '/date',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client, $sessionId);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        $yesterday = (new DateTimeImmutable('-1 day'))->format('Y-m-d');

        yield 'missing date is added after the registration has closed' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            // Only the date is taken from the request, the rest of the claim stays as it was.
            'payload' => ['playedAt' => $yesterday, 'estimatedTeams' => 99, 'announcementUrl' => null],
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) use ($yesterday) {
                $session = self::findSession($sessionId);
                static::assertSame($yesterday, $session->getPlayedAt()?->format('Y-m-d'));
                static::assertSame(10, $session->getEstimatedTeams());
                static::assertSame('https://example.com/announcement', $session->getAnnouncementUrl());

                // Results can be entered now.
                $client->request('GET', '/my/session-claims/' . $sessionId . '/squad');
                static::assertResponseIsSuccessful();
            },
        ];

        yield 'date that is already set can not be changed' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_with_date',
            'payload' => ['playedAt' => $yesterday],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                self::assertError('session_claim.error.date_already_set', $client);
                static::assertSame(
                    (new DateTimeImmutable('-3 days'))->format('Y-m-d'),
                    self::findSession($sessionId)->getPlayedAt()?->format('Y-m-d'),
                );
            },
        ];

        yield 'claim that is not approved' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date_pending',
            'payload' => ['playedAt' => $yesterday],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                self::assertError('session_claim.error.not_approved', $client);
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'submission of results is closed' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date_closed',
            'payload' => ['playedAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d')],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                self::assertError('session_claim.results_closed', $client);
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'date before the tournament' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => (new DateTimeImmutable('-31 days'))->format('Y-m-d')],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                self::assertError('session_claim.error.date_before_start', $client);
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'date after the tournament' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => (new DateTimeImmutable('+31 days'))->format('Y-m-d')],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                self::assertError('session_claim.error.date_after_end', $client);
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'empty date' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => null],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client) {
                self::assertError('session_claim.error.date_required', $client);
            },
        ];

        yield 'invalid date' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => 'yesterday'],
            'expectedStatus' => 422,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'player who does not represent the venue' => [
            'loginAs' => 'user_no_date_other',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => $yesterday],
            'expectedStatus' => 403,
            'afterCallback' => static function (KernelBrowser $client, int $sessionId) {
                static::assertNull(self::findSession($sessionId)->getPlayedAt());
            },
        ];

        yield 'throwable returns 500' => [
            'loginAs' => 'user_no_date_rep',
            'session' => 'session_no_date',
            'payload' => ['playedAt' => $yesterday],
            'expectedStatus' => 500,
            'afterCallback' => static function (KernelBrowser $client) {
                self::assertError('common.error', $client);
            },
            'mockSetup' => static function (self $test, KernelBrowser $client) {
                $client->disableReboot();
                $stub = $test->createStub(SessionClaimService::class);
                $stub->method('addDate')->willThrowException(new RuntimeException('unexpected'));
                static::getContainer()->set(SessionClaimService::class, $stub);
            },
        ];
    }

    private static function findSession(int $id): TournamentSession
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->find(TournamentSession::class, $id);
    }

    private static function assertError(string $expected, KernelBrowser $client): void
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        static::assertSame($expected, $body['error']);
    }
}
