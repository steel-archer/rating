<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Rating;

use App\Classic\Import\DTO\RatingTeamResultDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use App\Classic\Import\DTO\SummaryTeamDTO;
use App\Classic\Import\Rating\RatingTeamMatcher;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;
use PHPUnit\Framework\TestCase;

class RatingTeamMatcherTest extends TestCase
{
    public function testTeamsAreRecognisedByPointsAndForeignTeamsAreIgnored(): void
    {
        $tournament = $this->tournament([
            $this->ratingResult(1, 'Мінус один', '111000110100'),
            $this->ratingResult(2, 'Foreign team', '000000000001'),
        ]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('Мінус один', [3, 2, 1])], 'Тест');

        self::assertSame([], $match->problems);
        self::assertSame([], $match->warnings);
        self::assertCount(1, $match->teams);
        self::assertSame(1, $match->teams[0]->result->teamId);
    }

    public function testSamePointsAreToldApartByTheName(): void
    {
        $tournament = $this->tournament([
            $this->ratingResult(1, 'Альфа', '111000110100'),
            $this->ratingResult(2, 'Мінус Один', '111000110100'),
        ]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('Мінус один', [3, 2, 1])], 'Тест');

        self::assertSame(2, $match->teams[0]->result->teamId);
    }

    public function testSamePointsAreToldApartByTheKnownIdOfTheTeam(): void
    {
        $tournament = $this->tournament([
            $this->ratingResult(1, 'Сливки - Форс-Мажор', '111000110100'),
            $this->ratingResult(2, 'ЧЧЗЗ', '111000110100'),
        ]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('СФМ', [3, 2, 1])], 'Тест', ['СФМ' => [1]]);

        self::assertSame([], $match->problems);
        self::assertSame(1, $match->teams[0]->result->teamId);
    }

    public function testIdsKnownForOtherTeamsAreExcluded(): void
    {
        $tournament = $this->tournament([
            $this->ratingResult(1, 'Сливки - Форс-Мажор', '111000110100'),
            $this->ratingResult(2, 'ЧЧЗЗ', '111000110100'),
        ]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('СФМ', [3, 2, 1])], 'Тест', ['ЧЧЗЗ' => [2]]);

        self::assertSame(1, $match->teams[0]->result->teamId);
    }

    public function testNothingToChooseFromIsAProblem(): void
    {
        $tournament = $this->tournament([
            $this->ratingResult(1, 'Сливки - Форс-Мажор', '111000110100'),
            $this->ratingResult(2, 'ЧЧЗЗ', '111000110100'),
        ]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('СФМ', [3, 2, 1])], 'Тест');

        self::assertSame([], $match->teams);
        self::assertCount(1, $match->problems);
        self::assertStringContainsString('"СФМ" matches several results with the same points', $match->problems[0]);
    }

    public function testTeamWithOtherPointsIsFoundByNameWithAWarning(): void
    {
        $tournament = $this->tournament([$this->ratingResult(1, 'ХХХ', '111000110100')]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('ХХХ', [2, 2, 1])], 'Тест');

        self::assertSame([], $match->problems);
        self::assertSame(1, $match->teams[0]->result->teamId);
        self::assertCount(1, $match->warnings);
        self::assertStringContainsString('2, 2, 1 in the summary table but 3, 2, 1 on rating.chgk.info', $match->warnings[0]);
    }

    public function testTeamWithoutPointsAndWithoutResultIsLeftOut(): void
    {
        $match = $this->matcher()->match($this->tournament([]), [new SummaryTeamDTO('Тупак', [0, 0, 0])], 'Тест');

        self::assertSame([], $match->problems);
        self::assertSame([], $match->teams);
        self::assertStringContainsString('has no points', $match->warnings[0]);
    }

    public function testTeamWithPointsAndWithoutResultIsAProblem(): void
    {
        $match = $this->matcher()->match($this->tournament([]), [new SummaryTeamDTO('Тупак', [1, 0, 0])], 'Тест');

        self::assertCount(1, $match->problems);
        self::assertStringContainsString('is not found among the results', $match->problems[0]);
    }

    public function testSkippedTeamIsLeftOutWithAWarning(): void
    {
        $tournament = $this->tournament([$this->ratingResult(1, 'Мінус один', '111000110100')]);

        $match = $this->matcher()->match($tournament, [new SummaryTeamDTO('Мінус один', [3, 2, 1])], 'Тест', [], ['мінус один']);

        self::assertSame([], $match->teams);
        self::assertSame([], $match->problems);
        self::assertStringContainsString('left out as the project owner decided', $match->warnings[0]);
    }

    public function testTeamIsUsedOnlyOnce(): void
    {
        $tournament = $this->tournament([$this->ratingResult(1, 'Мінус один', '111000110100')]);

        $match = $this->matcher()->match(
            $tournament,
            [new SummaryTeamDTO('Мінус один', [3, 2, 1]), new SummaryTeamDTO('Копія', [3, 2, 1])],
            'Тест',
        );

        self::assertCount(1, $match->teams);
        self::assertCount(1, $match->problems);
    }

    /**
     * @param list<RatingTeamResultDTO> $teams
     */
    private function tournament(array $teams): RatingTournamentDTO
    {
        return new RatingTournamentDTO(1, [4, 4, 4], null, [], [], [], [], $teams);
    }

    private function ratingResult(int $id, string $name, string $mask): RatingTeamResultDTO
    {
        return new RatingTeamResultDTO($id, $name, 'Киев', $mask, []);
    }

    private function matcher(): RatingTeamMatcher
    {
        return new RatingTeamMatcher(new ImportTextNormalizer(), new StringSimilarity());
    }
}
