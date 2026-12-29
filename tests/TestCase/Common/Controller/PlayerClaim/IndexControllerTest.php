<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\PlayerClaim;

use App\Common\Entity\User;
use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class IndexControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testIndex(
        string $uri,
        array $fixtures,
        ?string $loginAs,
        int $expectedStatus,
        ?string $expectedRedirect,
        ?callable $afterCallback = null,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $client->request('GET', $uri);

        static::assertResponseStatusCodeSame($expectedStatus);
        if ($expectedRedirect !== null) {
            static::assertResponseRedirects($expectedRedirect);
        }

        if ($afterCallback !== null) {
            $afterCallback($client);
        }
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'anonymous gets redirected' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => null,
            'expectedStatus' => 302,
            'expectedRedirect' => null,
            'afterCallback' => null,
        ];

        yield 'regular user sees claim page with license and privacy links' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'expectedRedirect' => null,
            'afterCallback' => static function ($client) {
                static::assertSelectorExists('.checkbox-label a[href="/license"]');
                static::assertSelectorExists('.checkbox-label a[href="/privacy"]');
                static::assertSelectorTextContains('.checkbox-label', 'умови користування сервісом');
                static::assertSelectorTextContains('.checkbox-label', 'політикою конфіденційності');
            },
        ];

        yield 'regular user sees one form with suggestions, manual search and a locked submit button' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 200,
            'expectedRedirect' => null,
            'afterCallback' => static function ($client) {
                static::assertSelectorExists('form#player-claim-form[data-url="/player-claim"][data-similar-url="/player-claim/similar"]');
                foreach (['playerId', 'lastName', 'firstName', 'patronymic', 'countryId', 'townId'] as $name) {
                    static::assertSelectorExists(sprintf('form#player-claim-form [name="%s"]', $name));
                }
                static::assertInputValueSame('playerId', '');
                static::assertSelectorExists('turbo-frame#claim-similar[aria-live="polite"]');
                static::assertSelectorExists('#player-claim-status[role="alert"]');
                // The manual search stays available, collapsed, for a person who is not found by the typed name.
                static::assertSelectorExists('details.claim-manual-search turbo-frame#claim-search');
                static::assertSelectorNotExists('details.claim-manual-search[open]');
                static::assertSelectorExists('button[form="player-claim-form"][disabled]');
                static::assertSelectorExists('#player-claim-selected[hidden]');
            },
        ];

        yield 'user with player redirects to home' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_with_player',
            'expectedStatus' => 302,
            'expectedRedirect' => '/',
            'afterCallback' => null,
        ];

        yield 'admin redirects to home' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/users.yaml'],
            'loginAs' => 'user_admin',
            'expectedStatus' => 302,
            'expectedRedirect' => '/',
            'afterCallback' => null,
        ];

        yield 'user with pending claim redirects to submitted' => [
            'uri' => '/player-claim',
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims.yaml'],
            'loginAs' => 'user_regular',
            'expectedStatus' => 302,
            'expectedRedirect' => '/player-claim/submitted',
            'afterCallback' => null,
        ];
    }
}
