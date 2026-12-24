<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Entity;

use App\Classic\Entity\Tournament;
use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentStatus;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TournamentTest extends TestCase
{
    #[DataProvider('dataProvider')]
    public function testOpenAndFrozenStates(
        TournamentFormat $format,
        TournamentStatus $status,
        ?string $startedAt,
        ?string $registrationDeadline,
        ?string $submissionDeadline,
        bool $expectedRegistrationOpen,
        bool $expectedSubmissionOpen,
        bool $expectedFrozen,
    ): void {
        $tournament = new Tournament();
        $tournament->setFormat($format);
        $tournament->setStatus($status);
        $tournament->setStartedAt($startedAt === null ? null : new DateTimeImmutable($startedAt));
        $tournament->setRegistrationDeadline($registrationDeadline === null ? null : new DateTimeImmutable($registrationDeadline));
        $tournament->setSubmissionDeadline($submissionDeadline === null ? null : new DateTimeImmutable($submissionDeadline));

        self::assertSame($expectedRegistrationOpen, $tournament->isRegistrationOpen());
        self::assertSame($expectedSubmissionOpen, $tournament->isSubmissionOpen());
        self::assertSame($expectedFrozen, $tournament->isFrozen());
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'centralized without deadlines stays open' => [
            TournamentFormat::Centralized, TournamentStatus::Published, '-10 days', null, null, true, true, false,
        ];
        yield 'centralized with deadlines in the future stays open' => [
            TournamentFormat::Centralized, TournamentStatus::Published, '-10 days', '+1 day', '+2 days', true, true, false,
        ];
        yield 'centralized with deadlines in the past is archived' => [
            TournamentFormat::Centralized, TournamentStatus::Published, '-10 days', '-5 days', '-5 days', false, false, true,
        ];
        yield 'centralized draft is closed and not frozen' => [
            TournamentFormat::Centralized, TournamentStatus::Draft, '-10 days', '-5 days', '-5 days', false, false, false,
        ];
        yield 'distributed is frozen after the start' => [
            TournamentFormat::Distributed, TournamentStatus::Published, '-1 day', '+1 day', '+2 days', true, true, true,
        ];
        yield 'distributed is not frozen before the start' => [
            TournamentFormat::Distributed, TournamentStatus::Published, '+1 day', '+1 day', '+2 days', true, true, false,
        ];
    }
}
