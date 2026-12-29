<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\My\TeamManagement;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class IndexControllerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/team_management.yaml',
    ];

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testIndex(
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

        $client->request('GET', '/my/team');

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'requires login' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => null,
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'captain sees full page' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_captain',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $crawler = $client->getCrawler();
                $text = $crawler->text();
                static::assertStringContainsString('Альфа', $text);
                static::assertStringContainsString('Шевченко', $text);
                static::assertStringContainsString('Франко', $text);
                static::assertStringContainsString('Зробити капітаном', $text);

                // The unsaved squad lives in the script, so "Back" must not restore the page from the Turbo cache.
                static::assertSelectorExists('meta[name="turbo-cache-control"][content="no-cache"]');

                static::assertSelectorExists('#add-player-form[data-max-players="9"]');

                // Country field is prefilled in the edit-team form (cascades into town suggest).
                $countryValue = $crawler->filter('#team-country-id')->closest('.suggest-wrapper')
                    ->filter('[data-suggest-input]')->attr('value');
                static::assertSame('Україна', $countryValue);
            },
        ];

        yield 'member sees read-only page' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_member',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                $text = $client->getCrawler()->text();
                static::assertStringContainsString('Альфа', $text);
                static::assertStringContainsString('Піти з команди', $text);
                static::assertStringNotContainsString('Зробити капітаном', $text);
            },
        ];

        yield 'outsider sees empty state' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_outsider',
            'expectedStatus' => 200,
            'afterCallback' => static function (KernelBrowser $client) {
                static::assertStringContainsString('не входите до базового складу', $client->getCrawler()->text());
            },
        ];
    }
}
