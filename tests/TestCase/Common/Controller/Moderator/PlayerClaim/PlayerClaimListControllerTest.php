<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Controller\Moderator\PlayerClaim;

use App\Tests\FixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class PlayerClaimListControllerTest extends WebTestCase
{
    use FixturesTrait;

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testList(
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

        $crawler = $client->request('GET', '/moderator/player-claims');

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($crawler, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        $claimFixtures = ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims.yaml'];

        yield 'moderator sees every claim as a card' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(2, $crawler->filter('[data-claim-card]'));

                // The new claim has editable fields, its town resolves the country (Ukraine).
                $newCard = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_new_pending']->getId()));
                static::assertSame('Україна', $newCard->filter('input[placeholder="Країна"]')->attr('value'));
                static::assertSame('Новий', $newCard->filter('input[data-claim-last-name]')->attr('value'));
                static::assertCount(0, $newCard->filter('[data-claim-diff]'));

                // A claim submitted without corrections only names the player and has nothing to compare.
                $legacyCard = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_pending']->getId()));
                static::assertStringContainsString('Франко', $legacyCard->filter('.claim-target')->text());
                static::assertStringContainsString('не вносив виправлень', $legacyCard->text());
                static::assertCount(0, $legacyCard->filter('[data-claim-diff]'));
                static::assertCount(0, $legacyCard->filter('input[data-claim-last-name]'));
            },
        ];

        yield 'claim about an existing player shows the table of changes with contacts' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_proposal.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $card = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_proposal_all']->getId()));
                static::assertStringContainsString('Telegram: proposal_tg', $card->filter('.claim-contacts')->text());
                static::assertStringContainsString('+380501112233', $card->filter('.claim-contacts')->text());

                $diff = $card->filter('[data-claim-diff]');
                static::assertCount(1, $diff);
                // The moderator's decision is bound to the version of the player shown here.
                static::assertSame(
                    (string) $objects['player_proposal_all']->getUpdatedAt()->getTimestamp(),
                    $diff->attr('data-player-version'),
                );

                // The stored value is shown next to the editable proposal.
                $lastName = $diff->filter('tr[data-diff-row="lastName"]');
                static::assertSame('Адамус', $lastName->attr('data-current'));
                static::assertSame('Адамс', $lastName->filter('input[data-claim-last-name]')->attr('value'));
                static::assertSame('Адамівна', $diff->filter('input[data-claim-patronymic]')->attr('value'));
                static::assertSame('Львів', $diff->filter('input[data-claim-town]')->attr('value'));

                // Only the values that differ can be applied, and they start accepted.
                foreach (['lastName', 'patronymic', 'town'] as $field) {
                    $checkbox = $diff->filter(sprintf('input[data-claim-apply="%s"]', $field));
                    static::assertNotNull($checkbox->attr('checked'), $field);
                    static::assertNull($checkbox->attr('disabled'), $field);
                }
                $unchanged = $diff->filter('input[data-claim-apply="firstName"]');
                static::assertNull($unchanged->attr('checked'));
                static::assertNotNull($unchanged->attr('disabled'));

                static::assertStringContainsString('Є ще заявок на цього гравця: 1', $card->text());
            },
        ];

        yield 'claim without a patronymic offers to remove the stored one' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_proposal.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $card = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_proposal_clear']->getId()));
                $diff = $card->filter('[data-claim-diff]');
                static::assertSame('true', $diff->attr('data-clears-empty'));

                $row = $diff->filter('tr[data-diff-row="patronymic"]');
                static::assertSame('Побатькович', $row->attr('data-current'));
                // The input is empty, not filled with the stored value, and the removal can be accepted.
                static::assertSame('', $row->filter('input[data-claim-patronymic]')->attr('value'));
                static::assertNotNull($row->filter('input[data-claim-apply]')->attr('checked'));
            },
        ];

        yield 'claim without a town offers to remove the stored one' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_proposal.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $card = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_proposal_no_town']->getId()));
                $row = $card->filter('tr[data-diff-row="town"]');
                static::assertSame('Київ', $row->attr('data-current'));
                // The input is empty, not filled with the stored town, and the removal can be accepted.
                static::assertSame('', $row->filter('input[data-claim-town]')->attr('value'));
                static::assertNotNull($row->filter('input[data-claim-apply]')->attr('checked'));
            },
        ];

        yield 'claim about a player who already has an account can only be rejected' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_conflict.yaml'],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $card = $crawler->filter(sprintf('[data-claim-card="%d"]', $objects['player_claim_already_taken']->getId()));
                static::assertStringContainsString('уже привʼязаний до іншого акаунта', $card->filter('.flash-error')->text());
                static::assertNotNull($card->filter('button[data-player-claim-approve]')->attr('disabled'));
                static::assertNull($card->filter('button[data-player-claim-reject]')->attr('disabled'));
            },
        ];

        yield 'new claim shows country resolved from stored country relation' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/tournaments.yaml', 'Entity/users.yaml', 'Entity/player_claims_new_town.yaml'],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // player_claim_new_with_town_name is linked to Ukraine via its country relation.
                static::assertSame('Україна', $crawler->filter('input[placeholder="Країна"]')->attr('value'));
            },
        ];

        yield 'new claim shows foreign country from the directory' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/countries_baltic.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_foreign_country.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                // player_claim_new_with_foreign_country is linked to Lithuania.
                static::assertSame('Литва', $crawler->filter('input[placeholder="Країна"]')->attr('value'));
            },
        ];

        yield 'new claim shows free players with the same name and link button' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_duplicate.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertStringContainsString('Схожі гравці', $crawler->filter('[data-claim-card]')->text());
                $playerId = (string) $objects['player_duplicate_free']->getId();
                $linkButtons = $crawler->filter('button[data-player-claim-approve][data-player-id]');
                static::assertCount(1, $linkButtons);
                static::assertSame($playerId, $linkButtons->attr('data-player-id'));
                static::assertSame(
                    (string) $objects['player_claim_new_duplicate']->getId(),
                    $linkButtons->attr('data-player-claim-approve'),
                );
                // The patronymic is editable and prefilled with the submitted value.
                static::assertSame('Олегович', $crawler->filter('input[data-claim-patronymic]')->attr('value'));
            },
        ];

        yield 'new claim without location has editable names and country, town is locked until country is chosen' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_no_location.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertSame('Андрюхін', $crawler->filter('input[data-claim-last-name]')->attr('value'));
                static::assertSame('Сергї', $crawler->filter('input[data-claim-first-name]')->attr('value'));
                static::assertSame('', $crawler->filter('input[data-claim-country]')->attr('value'));
                $claimId = (string) $objects['player_claim_new_no_location']->getId();
                static::assertSame('claim-country-' . $claimId, $crawler->filter('input[data-claim-country]')->attr('id'));
                $townWrapper = $crawler->filter('.claim-town-wrapper');
                static::assertSame('claim-country-' . $claimId, $townWrapper->attr('data-suggest-country'));
                static::assertNotNull($townWrapper->attr('data-suggest-require-country'));
            },
        ];

        yield 'new claim with a typo in the name still finds the similar free player' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_similar.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $linkButtons = $crawler->filter('button[data-player-claim-approve][data-player-id]');
                // Only the player with the same last name and a near-identical first name is suggested.
                static::assertCount(1, $linkButtons);
                static::assertSame(
                    (string) $objects['player_similar_free']->getId(),
                    $linkButtons->attr('data-player-id'),
                );
                static::assertStringContainsString('Андрюхін Сергій', $crawler->filter('.claim-link-panel h4')->text());
            },
        ];

        yield 'similar player with an account is listed first as taken and has no link button' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_similarity.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $claimId = (string) $objects['player_claim_sim_typo']->getId();
                $row = $crawler->filter(sprintf('button[data-player-claim-approve="%s"]', $claimId))->first()->closest('[data-claim-card]');
                static::assertNotNull($row);
                $text = $row->text();
                // The exact match that already has an account goes first, then the typo match without one.
                static::assertStringContainsString('вже має акаунт', $text);
                static::assertLessThan(strpos($text, 'Адамус Тетяна'), strpos($text, 'Адамс Тетяна'));
                // Only the player without an account can be linked.
                $linkButtons = $row->filter('button[data-player-id]');
                static::assertCount(1, $linkButtons);
                static::assertSame((string) $objects['player_sim_free']->getId(), $linkButtons->attr('data-player-id'));
                // The table of changes for linking carries the version of the player it compares with.
                static::assertSame(
                    (string) $objects['player_sim_free']->getUpdatedAt()->getTimestamp(),
                    $row->filter('.claim-link-panel [data-claim-diff]')->attr('data-player-version'),
                );
            },
        ];

        yield 'claim with swapped last and first names finds the player' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_similarity.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $claimId = (string) $objects['player_claim_sim_swapped']->getId();
                $row = $crawler->filter(sprintf('button[data-player-claim-approve="%s"]', $claimId))->first()->closest('[data-claim-card]');
                static::assertNotNull($row);
                $linkButtons = $row->filter('button[data-player-id]');
                static::assertCount(1, $linkButtons);
                static::assertSame((string) $objects['player_sim_swapped']->getId(), $linkButtons->attr('data-player-id'));
                static::assertStringContainsString('Мельник Оксана', $row->filter('.claim-link-panel h4')->text());
            },
        ];

        yield 'pending claims of different users about the same person point at each other' => [
            'fixtures' => [
                'Entity/base.yaml',
                'Entity/tournaments.yaml',
                'Entity/users.yaml',
                'Entity/player_claims_similarity.yaml',
            ],
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                $firstId = (string) $objects['player_claim_sim_twin_first']->getId();
                $row = $crawler->filter(sprintf('button[data-player-claim-approve="%s"]', $firstId))->first()->closest('[data-claim-card]');
                static::assertNotNull($row);
                static::assertStringContainsString('Схожі заявки:', $row->text());
                static::assertStringContainsString('Шевчено Остап (sim_twin_second@example.com)', $row->text());
                static::assertStringNotContainsString('sim_twin_first@example.com)', $row->filter('.claim-warning')->text());

                // A claim without look-alikes among the others shows no such hint.
                $typoId = (string) $objects['player_claim_sim_typo']->getId();
                $typoRow = $crawler->filter(sprintf('button[data-player-claim-approve="%s"]', $typoId))->first()->closest('[data-claim-card]');
                static::assertNotNull($typoRow);
                static::assertStringNotContainsString('Схожі заявки:', $typoRow->text());
            },
        ];

        yield 'new claim without matching free player shows no link buttons' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_admin',
            'expectedStatus' => 200,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
                static::assertCount(0, $crawler->filter('button[data-player-id]'));
                static::assertStringNotContainsString('Схожі гравці', $crawler->filter('[data-claim-card]')->text());
            },
        ];

        yield 'regular user gets 403' => [
            'fixtures' => $claimFixtures,
            'loginAs' => 'user_regular',
            'expectedStatus' => 403,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];

        yield 'anonymous gets redirected' => [
            'fixtures' => $claimFixtures,
            'loginAs' => null,
            'expectedStatus' => 302,
            'afterCallback' => static function (Crawler $crawler, array $objects) {
            },
        ];
    }
}
