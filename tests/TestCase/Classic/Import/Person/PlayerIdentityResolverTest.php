<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Person;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Enum\PlayerDecisionReason;
use App\Classic\Import\Person\NameOrderResolver;
use App\Classic\Import\Person\PersonNameCleaner;
use App\Classic\Import\Person\PlayerIdentityResolver;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class PlayerIdentityResolverTest extends TestCase
{
    /**
     * @param list<PersonMentionDTO>  $mentions
     * @param list<ExistingPlayerDTO> $existingPlayers
     * @param list<PlayerMappingDTO>  $mappings
     */
    #[DataProvider('resolveProvider')]
    public function testResolve(
        array $mentions,
        array $existingPlayers,
        array $mappings,
        callable $afterCallback,
    ): void {
        $afterCallback($this->createResolver()->resolve($mentions, $existingPlayers, $mappings));
    }

    /**
     * @return iterable<string, array{
     *     mentions: list<PersonMentionDTO>,
     *     existingPlayers: list<ExistingPlayerDTO>,
     *     mappings: list<PlayerMappingDTO>,
     *     afterCallback: callable,
     * }>
     */
    public static function resolveProvider(): iterable
    {
        yield 'mentions of one person are merged and the patronymic is taken from where it is written' => [
            'mentions' => [
                self::mention('Іваненко Іван', 'А'),
                self::mention("Іваненко Іван Петрович (айді 123)", 'Б', MentionRole::Captain),
                self::mention('іваненко іван', 'Б', MentionRole::Substitute),
            ],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame(3, $result->mentionCount);
                self::assertSame(3, $result->players[0]->mentionCount);
                self::assertSame('Іваненко', $result->players[0]->name->lastName);
                self::assertSame('Іван', $result->players[0]->name->firstName);
                self::assertSame('Петрович', $result->players[0]->name->patronymic);
                self::assertSame(['А', 'Б'], $result->players[0]->teams);
                self::assertSame([123], $result->players[0]->ratingIds);
                self::assertNull($result->players[0]->existingId);
                self::assertSame([], $result->decisions);
                self::assertSame([], $result->guessedOrders);
            },
        ];

        yield 'an exact name in the database is matched, whatever the word order' => [
            'mentions' => [
                self::mention('Філатов Євген Сергійович', 'А'),
                self::mention('Євген Філатов', 'Б'),
            ],
            'existingPlayers' => [self::existing(5, 'Філатов', 'Євген', 'Сергійович')],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame(5, $result->players[0]->existingId);
                self::assertSame(2, $result->players[0]->mentionCount);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a name that differs from a database player by one letter is a decision' => [
            'mentions' => [self::mention('Криволапов Валерій Ігоревич', 'Квартира № 29')],
            'existingPlayers' => [self::existing(17, 'Криволапов', 'Валерий', 'Ігорович')],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertNull($result->players[0]->existingId);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::NearExisting, $result->decisions[0]->reason);
                self::assertSame(['Криволапов Валерій Ігоревич'], $result->decisions[0]->spellings);
                self::assertSame(['Криволапов Валерий Ігорович (id 17)'], $result->decisions[0]->candidates);
                self::assertSame(['Квартира № 29'], $result->decisions[0]->teams);
            },
        ];

        yield 'the same name with another patronymic as a database player is a decision' => [
            'mentions' => [self::mention('Островський Володимир Олексійович', 'А')],
            'existingPlayers' => [self::existing(3, 'Островський', 'Володимир', 'Сергійович')],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertNull($result->players[0]->existingId);
                self::assertSame(PlayerDecisionReason::NearExisting, $result->decisions[0]->reason);
            },
        ];

        yield 'several database players with the same name are ambiguous' => [
            'mentions' => [self::mention('Петренко Іван Іванович', 'А')],
            'existingPlayers' => [
                self::existing(1, 'Петренко', 'Іван', null),
                self::existing(2, 'Петренко', 'Іван', null),
            ],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertNull($result->players[0]->existingId);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::AmbiguousExisting, $result->decisions[0]->reason);
                self::assertCount(2, $result->decisions[0]->candidates);
            },
        ];

        yield 'a name with an unclear word order is a decision and no player is made of it' => [
            'mentions' => [self::mention('Альбіна Кіт', 'Highlander'), self::mention('Альбіна Кіт', 'Інша')],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertSame([], $result->players);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::OrderUnclear, $result->decisions[0]->reason);
                self::assertSame(['Альбіна Кіт'], $result->decisions[0]->spellings);
                self::assertSame(['Highlander', 'Інша'], $result->decisions[0]->teams);
            },
        ];

        yield 'two patronymic spellings of one person are a decision' => [
            'mentions' => [
                self::mention('Попович Наталія Валерієвна', 'А'),
                self::mention('Попович Наталія Валеріївна', 'Б'),
            ],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::PatronymicConflict, $result->decisions[0]->reason);
                self::assertEqualsCanonicalizing(['Валерієвна', 'Валеріївна'], $result->decisions[0]->candidates);
                self::assertCount(2, $result->decisions[0]->spellings);
            },
        ];

        yield 'two names that look alike are reported once, with both spellings' => [
            'mentions' => [self::mention('Павлюк Сергій', 'А'), self::mention('Павлюк Сергй', 'Б')],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::NearSource, $result->decisions[0]->reason);
                self::assertEqualsCanonicalizing(['Павлюк Сергій', 'Павлюк Сергй'], $result->decisions[0]->spellings);
            },
        ];

        yield 'different people with the same last name are not reported' => [
            'mentions' => [self::mention('Вахрів Ірина Ігорівна', 'А'), self::mention('Вахрів Тарас Зіновійович', 'А')],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a guessed word order is listed' => [
            'mentions' => [self::mention('Айдер Усеінов', 'А')],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame('Усеінов', $result->players[0]->name->lastName);
                self::assertCount(1, $result->guessedOrders);
                self::assertSame('Айдер Усеінов', $result->guessedOrders[0]->sourceName);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a mapping to a database player settles a near name' => [
            'mentions' => [self::mention('Криволапов Валерій Ігоревич', 'А')],
            'existingPlayers' => [self::existing(17, 'Криволапов', 'Валерий', 'Ігорович')],
            'mappings' => [new PlayerMappingDTO('Криволапов Валерій Ігоревич', null, 17, null)],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame(17, $result->players[0]->existingId);
                self::assertSame('Валерий', $result->players[0]->name->firstName);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a mapping with a name settles an unclear word order' => [
            'mentions' => [self::mention('Альбіна Кіт', 'А'), self::mention('Кіт Альбіна', 'А')],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Альбіна Кіт', null, null, new PersonNameDTO('Кіт', 'Альбіна', null)),
                new PlayerMappingDTO('Кіт Альбіна', null, null, new PersonNameDTO('Кіт', 'Альбіна', null)),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame(2, $result->players[0]->mentionCount);
                self::assertSame('Кіт', $result->players[0]->name->lastName);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'new players agreed in the mapping are not reported as alike, and their order is not "guessed"' => [
            'mentions' => [self::mention('Павлюк Сергій', 'А'), self::mention('Павлюк Сергй', 'Б')],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Павлюк Сергій', null, null, null),
                new PlayerMappingDTO('Павлюк Сергй', null, null, null),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertSame([], $result->decisions);
                self::assertSame([], $result->guessedOrders);
            },
        ];

        yield 'the team column tells two namesakes of the database apart' => [
            'mentions' => [self::mention('Петренко Іван', 'А'), self::mention('Петренко Іван', 'Б')],
            'existingPlayers' => [
                self::existing(7, 'Петренко', 'Іван', 'Ігорович'),
                self::existing(8, 'Петренко', 'Іван', 'Петрович'),
            ],
            'mappings' => [
                new PlayerMappingDTO('Петренко Іван', 'А', 7, null),
                new PlayerMappingDTO('Петренко Іван', 'Б', 8, null),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertSame([7, 8], array_map(static fn($player): ?int => $player->existingId, $result->players));
                self::assertSame([['А'], ['Б']], array_map(static fn($player): array => $player->teams, $result->players));
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'without the team column the same name in another team stays ambiguous' => [
            'mentions' => [self::mention('Петренко Іван', 'А')],
            'existingPlayers' => [
                self::existing(7, 'Петренко', 'Іван', 'Ігорович'),
                self::existing(8, 'Петренко', 'Іван', 'Петрович'),
            ],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertSame(PlayerDecisionReason::AmbiguousExisting, $result->decisions[0]->reason);
            },
        ];

        yield 'namesakes with different patronymics named by the owner are different people' => [
            'mentions' => [
                self::mention('Дузенко Роман Миколайович', 'ЧЧЗЗ'),
                self::mention('Дузенко Роман Сергійович', 'Збірна Полтави'),
            ],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Дузенко Роман Миколайович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new PlayerMappingDTO('Дузенко Роман Сергійович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Сергійович')),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertSame(
                    ['Миколайович', 'Сергійович'],
                    array_map(static fn($player): ?string => $player->name->patronymic, $result->players),
                );
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a mention without a patronymic is given to a namesake by the team column' => [
            'mentions' => [
                self::mention('Дузенко Роман', 'ЧЧЗЗ'),
                self::mention('Дузенко Роман Миколайович', 'ЧЧЗЗ'),
                self::mention('Дузенко Роман Сергійович', 'Збірна Полтави'),
            ],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Дузенко Роман', 'ЧЧЗЗ', null, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new PlayerMappingDTO('Дузенко Роман Миколайович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new PlayerMappingDTO('Дузенко Роман Сергійович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Сергійович')),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(2, $result->players);
                self::assertSame([2, 1], array_map(static fn($player): int => $player->mentionCount, $result->players));
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a mention without a patronymic joins the only namesake with a named patronymic' => [
            'mentions' => [self::mention('Іваненко Іван', 'А'), self::mention('Іваненко Іван Петрович', 'Б')],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Іваненко Іван Петрович', null, null, new PersonNameDTO('Іваненко', 'Іван', 'Петрович')),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame(2, $result->players[0]->mentionCount);
                self::assertSame('Петрович', $result->players[0]->name->patronymic);
                self::assertEqualsCanonicalizing(['А', 'Б'], $result->players[0]->teams);
                self::assertSame([], $result->decisions);
            },
        ];

        yield 'a mention without a patronymic next to several namesakes is a decision' => [
            'mentions' => [
                self::mention('Дузенко Роман', 'ЧЧЗЗ'),
                self::mention('Дузенко Роман Миколайович', 'ЧЧЗЗ'),
                self::mention('Дузенко Роман Сергійович', 'Збірна Полтави'),
            ],
            'existingPlayers' => [],
            'mappings' => [
                new PlayerMappingDTO('Дузенко Роман Миколайович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new PlayerMappingDTO('Дузенко Роман Сергійович', null, null, new PersonNameDTO('Дузенко', 'Роман', 'Сергійович')),
            ],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(3, $result->players);
                self::assertCount(1, $result->decisions);
                self::assertSame(PlayerDecisionReason::PatronymicConflict, $result->decisions[0]->reason);
                self::assertSame(['Дузенко Роман'], $result->decisions[0]->spellings);
                self::assertEqualsCanonicalizing(['Миколайович', 'Сергійович'], $result->decisions[0]->candidates);
            },
        ];

        yield 'officials have no team' => [
            'mentions' => [self::mention('Сибіряк Євгеній Олексійович', null, MentionRole::Official)],
            'existingPlayers' => [],
            'mappings' => [],
            'afterCallback' => static function (PlayerResolutionDTO $result): void {
                self::assertCount(1, $result->players);
                self::assertSame([], $result->players[0]->teams);
                self::assertSame(['Сибіряк Євгеній Олексійович'], $result->players[0]->spellings);
            },
        ];
    }

    public function testMappingToAPlayerThatDoesNotExistIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('player 99');

        $this->createResolver()->resolve(
            [self::mention('Петренко Іван', 'А')],
            [self::existing(1, 'Інший', 'Гравець', null)],
            [new PlayerMappingDTO('Петренко Іван', null, 99, null)],
        );
    }

    public function testTwoDifferentDecisionsForOneNameAreRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('two different decisions');

        $this->createResolver()->resolve(
            [self::mention('Петренко Іван', 'А')],
            [self::existing(1, 'Петренко', 'Іван', null)],
            [
                new PlayerMappingDTO('Петренко Іван', null, 1, null),
                new PlayerMappingDTO('петренко іван', null, null, null),
            ],
        );
    }

    private static function mention(string $name, ?string $team, MentionRole $role = MentionRole::Player): PersonMentionDTO
    {
        return new PersonMentionDTO($name, $team, $role, 'test');
    }

    private static function existing(int $id, string $lastName, string $firstName, ?string $patronymic): ExistingPlayerDTO
    {
        return new ExistingPlayerDTO($id, new PersonNameDTO($lastName, $firstName, $patronymic));
    }

    private function createResolver(): PlayerIdentityResolver
    {
        $normalizer = new ImportTextNormalizer();

        return new PlayerIdentityResolver(
            new PersonNameCleaner($normalizer),
            new NameOrderResolver(),
            $normalizer,
            new StringSimilarity(),
        );
    }
}
