<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Rating;

use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\RatingPersonDTO;
use App\Classic\Import\DTO\RatingPlayerMappingDTO;
use App\Classic\Import\Rating\RatingPlayerResolver;
use App\Classic\Import\Rating\UkrainianNameTranslator;
use PHPUnit\Framework\TestCase;

class RatingPlayerResolverTest extends TestCase
{
    public function testPersonIsMatchedWithAPlayerOfTheDatabase(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Филатов', 'Евгений', 'Сергеевич')],
            [new ExistingPlayerDTO(2, new PersonNameDTO('Філатов', 'Євген', 'Сергійович'))],
            [],
        );

        self::assertSame([], $result->problems);
        self::assertSame(2, $result->players[1]->existingId);
        self::assertSame('Філатов Євген Сергійович', $result->players[1]->name->fullName());
        self::assertFalse($result->players[1]->guessed);
    }

    public function testPatronymicIsOptionalWhenOnlyOneSideHasIt(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Шевченко', 'Тарас', null)],
            [new ExistingPlayerDTO(2, new PersonNameDTO('Шевченко', 'Тарас', 'Григорович'))],
            [],
        );

        self::assertSame(2, $result->players[1]->existingId);
    }

    public function testDifferentPatronymicsAreDifferentPeople(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Шевченко', 'Тарас', 'Іванович')],
            [new ExistingPlayerDTO(2, new PersonNameDTO('Шевченко', 'Тарас', 'Григорович'))],
            [],
        );

        self::assertNull($result->players[1]->existingId);
        self::assertTrue($result->players[1]->guessed);
        self::assertSame('Шевченко Тарас Іванович', $result->players[1]->name->fullName());
    }

    public function testUnknownPersonGetsATranslatedName(): void
    {
        $result = $this->resolver()->resolve([new RatingPersonDTO(1, 'Вахрив', 'Тарас', 'Зиновьевич')], [], []);

        self::assertNull($result->players[1]->existingId);
        self::assertTrue($result->players[1]->guessed);
        self::assertSame('Вахрів Тарас', $result->players[1]->name->lastName . ' ' . $result->players[1]->name->firstName);
    }

    public function testSeveralPlayersThatFitNeedADecision(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Дузенко', 'Роман', null)],
            [
                new ExistingPlayerDTO(45, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new ExistingPlayerDTO(397, new PersonNameDTO('Дузенко', 'Роман', 'Сергійович')),
            ],
            [],
        );

        self::assertArrayNotHasKey(1, $result->players);
        self::assertCount(1, $result->problems);
        self::assertStringContainsString('rating-player-mapping.csv', $result->problems[0]);
    }

    public function testDecisionOfTheOwnerWins(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Дузенко', 'Роман', null), new RatingPersonDTO(2, 'Новак', 'Петро', null)],
            [
                new ExistingPlayerDTO(45, new PersonNameDTO('Дузенко', 'Роман', 'Миколайович')),
                new ExistingPlayerDTO(397, new PersonNameDTO('Дузенко', 'Роман', 'Сергійович')),
            ],
            [
                1 => new RatingPlayerMappingDTO(1, 397, null),
                2 => new RatingPlayerMappingDTO(2, null, new PersonNameDTO('Новак', 'Петро', 'Іванович')),
            ],
        );

        self::assertSame([], $result->problems);
        self::assertSame(397, $result->players[1]->existingId);
        self::assertSame('Дузенко Роман Сергійович', $result->players[1]->name->fullName());
        self::assertNull($result->players[2]->existingId);
        self::assertFalse($result->players[2]->guessed);
        self::assertSame('Новак Петро Іванович', $result->players[2]->name->fullName());
    }

    public function testMappingToAMissingPlayerIsAProblem(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Новак', 'Петро', null)],
            [],
            [1 => new RatingPlayerMappingDTO(1, 999, null)],
        );

        self::assertCount(1, $result->problems);
        self::assertStringContainsString('player 999', $result->problems[0]);
    }

    public function testPersonWithoutPatronymicJoinsTheSameNameWithOne(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Маринина', 'Ольга', null), new RatingPersonDTO(2, 'Маринина', 'Ольга', 'Александровна')],
            [],
            [],
        );

        self::assertSame('Мариніна Ольга Олександрівна', $result->players[1]->name->fullName());
        self::assertSame('Мариніна Ольга Олександрівна', $result->players[2]->name->fullName());
        self::assertCount(1, $result->warnings);
        // They are one new player: the first rating id is shared.
        self::assertNull($result->players[1]->sharedId);
        self::assertSame(1, $result->players[2]->sharedId);
    }

    public function testPersonWithoutPatronymicStaysWhenNamesakesHaveDifferentOnes(): void
    {
        $result = $this->resolver()->resolve(
            [
                new RatingPersonDTO(1, 'Новак', 'Петро', null),
                new RatingPersonDTO(2, 'Новак', 'Петро', 'Іванович'),
                new RatingPersonDTO(3, 'Новак', 'Петро', 'Сергійович'),
            ],
            [],
            [],
        );

        self::assertSame('Новак Петро', $result->players[1]->name->fullName());
    }

    public function testTwoRatingIdsOfOnePersonAreReported(): void
    {
        $result = $this->resolver()->resolve(
            [new RatingPersonDTO(1, 'Новак', 'Петр', null), new RatingPersonDTO(2, 'Новак', 'Петро', null)],
            [],
            [],
        );

        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('rating ids 1, 2', $result->warnings[0]);
    }

    private function resolver(): RatingPlayerResolver
    {
        return new RatingPlayerResolver(new UkrainianNameTranslator());
    }
}
