<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Team;

use App\Classic\Import\DTO\SourceTeamNameDTO;
use App\Classic\Import\DTO\TeamAliasDTO;
use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\Team\TeamNameResolver;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class TeamNameResolverTest extends TestCase
{
    /**
     * @param list<SourceTeamNameDTO> $names
     * @param list<TeamAliasDTO>      $aliases
     */
    #[DataProvider('resolveProvider')]
    public function testResolve(array $names, array $aliases, callable $afterCallback): void
    {
        $afterCallback($this->createResolver()->resolve($names, $aliases));
    }

    /**
     * @return iterable<string, array{names: list<SourceTeamNameDTO>, aliases: list<TeamAliasDTO>, afterCallback: callable}>
     */
    public static function resolveProvider(): iterable
    {
        yield 'trivial variants are merged and the most frequent spelling is shown' => [
            'names' => [
                self::sourceName('Мінус один', 'Київ', 'a'),
                self::sourceName('Мінус один', 'Київ', 'b'),
                self::sourceName('Мінус Один', null, 'c'),
            ],
            'aliases' => [],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(1, $result->teams);
                self::assertSame('Мінус один', $result->teams[0]->canonicalName);
                self::assertEqualsCanonicalizing(['Мінус один', 'Мінус Один'], $result->teams[0]->spellings);
                self::assertEqualsCanonicalizing(['a', 'b', 'c'], $result->teams[0]->sources);
                self::assertSame(['Київ'], $result->teams[0]->cities);
                self::assertSame([], $result->similarPairs);
            },
        ];

        yield 'an alias decides the canonical name and merges the variants' => [
            'names' => [
                self::sourceName('Квартира №29', null, 'a'),
                self::sourceName('Квартира №29', null, 'b'),
                self::sourceName('Квартира № 29', null, 'c'),
            ],
            'aliases' => [
                new TeamAliasDTO('Квартира №29', 'Квартира № 29', null),
                new TeamAliasDTO('Квартира № 29', 'Квартира № 29', null),
            ],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(1, $result->teams);
                self::assertSame('Квартира № 29', $result->teams[0]->canonicalName);
                self::assertSame([], $result->similarPairs);
            },
        ];

        yield 'non-trivial variants without a decision stay separate and are reported' => [
            'names' => [
                self::sourceName('Команда номер 2', null, 'a'),
                self::sourceName('Команда №2', null, 'b'),
            ],
            'aliases' => [],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(2, $result->teams);
                self::assertCount(1, $result->similarPairs);
                self::assertSame('Команда номер 2', $result->similarPairs[0]->first);
                self::assertSame('Команда №2', $result->similarPairs[0]->second);
                self::assertGreaterThanOrEqual(0.72, $result->similarPairs[0]->ratio);
            },
        ];

        yield 'names that both have an explicit row are not reported as similar' => [
            'names' => [
                self::sourceName('Lorem City', null, 'a'),
                self::sourceName('Lorem United', null, 'a'),
            ],
            'aliases' => [
                new TeamAliasDTO('Lorem City', 'Lorem City', null),
                new TeamAliasDTO('Lorem United', 'Lorem United', null),
            ],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(2, $result->teams);
                self::assertSame([], $result->similarPairs);
            },
        ];

        yield 'only one of two similar names is agreed: still reported' => [
            'names' => [
                self::sourceName('Lorem City', null, 'a'),
                self::sourceName('Lorem United', null, 'a'),
            ],
            'aliases' => [new TeamAliasDTO('Lorem City', 'Lorem City', null)],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(1, $result->similarPairs);
            },
        ];

        yield 'distinct cities are collected without duplicates' => [
            'names' => [
                self::sourceName('Дракони', 'Львів', 'a'),
                self::sourceName('Дракони', 'Львів', 'b'),
                self::sourceName('Дракони', 'Збірна', 'c'),
                self::sourceName('Дракони', null, 'd'),
            ],
            'aliases' => [],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertCount(1, $result->teams);
                self::assertEqualsCanonicalizing(['Львів', 'Збірна'], $result->teams[0]->cities);
            },
        ];

        yield 'a town from the aliases is attached to the team' => [
            'names' => [self::sourceName('Деруни', 'Дніпро/Харків', 'a')],
            'aliases' => [new TeamAliasDTO('Деруни', 'Деруни', 'Збірна')],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertSame('Збірна', $result->teams[0]->townOverride);
            },
        ];

        yield 'teams are sorted by name ignoring case' => [
            'names' => [
                self::sourceName('зебра', null, 'a'),
                self::sourceName('Альфа', null, 'a'),
                self::sourceName('Бета', null, 'a'),
            ],
            'aliases' => [],
            'afterCallback' => static function (TeamResolutionDTO $result): void {
                self::assertSame(
                    ['Альфа', 'Бета', 'зебра'],
                    array_map(static fn($team): string => $team->canonicalName, $result->teams),
                );
            },
        ];
    }

    /**
     * @param list<TeamAliasDTO> $aliases
     */
    #[DataProvider('invalidAliasesProvider')]
    public function testInvalidAliasesAreRejected(array $aliases, string $expectedMessage): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $this->createResolver()->resolve([self::sourceName('Мінус один', null, 'a')], $aliases);
    }

    /**
     * @return iterable<string, array{aliases: list<TeamAliasDTO>, expectedMessage: string}>
     */
    public static function invalidAliasesProvider(): iterable
    {
        yield 'one spelling mapped to two names' => [
            'aliases' => [
                new TeamAliasDTO('Мінус один', 'Мінус один', null),
                new TeamAliasDTO('мінус Один', 'Інша назва', null),
            ],
            'expectedMessage' => 'is mapped to different names',
        ];

        yield 'one team with two towns' => [
            'aliases' => [
                new TeamAliasDTO('Мінус один', 'Мінус один', 'Київ'),
                new TeamAliasDTO('Мінус Один', 'Мінус один', 'Львів'),
            ],
            'expectedMessage' => 'has different towns',
        ];
    }

    private static function sourceName(string $name, ?string $city, string $source): SourceTeamNameDTO
    {
        return new SourceTeamNameDTO($name, $city, $source);
    }

    private function createResolver(): TeamNameResolver
    {
        return new TeamNameResolver(new ImportTextNormalizer(), new StringSimilarity());
    }
}
