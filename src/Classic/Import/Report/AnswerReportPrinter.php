<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\TournamentCheckDTO;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console report about the check of answers and results.
 */
final readonly class AnswerReportPrinter
{
    private const int ISSUES_LIMIT = 20;

    /**
     * @param list<TournamentCheckDTO> $checks
     *
     * @return int number of issues found
     */
    public function print(SymfonyStyle $io, array $checks): int
    {
        $io->title('[DRY RUN] Answers and results');
        $rows = [];
        $issuesTotal = 0;
        foreach ($checks as $check) {
            $rows[] = [
                $check->tournamentName,
                (string) $check->toursCount,
                (string) $check->questionsCount,
                (string) $check->removedQuestionsCount,
                (string) count($check->scores),
                $check->skipNote === null ? (string) count($check->issues) : 'skipped',
            ];
            $issuesTotal += count($check->issues);
        }
        $io->table(['Tournament', 'Tours', 'Questions', 'Removed', 'Teams with full answers', 'Issues'], $rows);

        foreach ($checks as $check) {
            if ($check->skipNote !== null) {
                $io->note($check->tournamentName . ': ' . $check->skipNote);
            }
            if ($check->warnings !== []) {
                $io->warning($check->tournamentName . ":\n" . implode("\n", $check->warnings));
            }
            if ($check->notes !== []) {
                $io->note($check->notes);
            }
            if ($check->issues === []) {
                continue;
            }
            $io->section($check->tournamentName . ': issues');
            $io->listing(array_slice($check->issues, 0, self::ISSUES_LIMIT));
            if (count($check->issues) > self::ISSUES_LIMIT) {
                $io->text('... and ' . (count($check->issues) - self::ISSUES_LIMIT) . ' more (all of them are in the --report file).');
            }
        }

        return $issuesTotal;
    }
}
