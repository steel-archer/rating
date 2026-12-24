<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\TournamentCheckDTO;
use RuntimeException;

/**
 * Writes the full check of answers and results into a Markdown file.
 */
final readonly class AnswerReportWriter
{
    /**
     * @param list<TournamentCheckDTO> $checks
     *
     * @throws RuntimeException
     */
    public function write(string $path, array $checks): void
    {
        $lines = ['# Answers and results check', ''];
        foreach ($checks as $check) {
            $lines[] = '## ' . $check->tournamentName;
            $lines[] = '';
            if ($check->skipNote !== null) {
                $lines[] = 'Skipped: ' . $check->skipNote . '.';
                $lines[] = '';
                continue;
            }
            $lines[] = sprintf(
                '%d tour(s), %d question(s), %d removed, %d team(s) with full answers.',
                $check->toursCount,
                $check->questionsCount,
                $check->removedQuestionsCount,
                count($check->scores),
            );
            $lines[] = '';
            if ($check->warnings !== []) {
                $lines[] = '### Warnings';
                $lines[] = '';
                foreach ($check->warnings as $warning) {
                    $lines[] = '- ' . $warning;
                }
                $lines[] = '';
            }
            if ($check->notes !== []) {
                $lines[] = '### Notes';
                $lines[] = '';
                foreach ($check->notes as $note) {
                    $lines[] = '- ' . $note;
                }
                $lines[] = '';
            }
            $lines[] = '### Issues (' . count($check->issues) . ')';
            $lines[] = '';
            foreach ($check->issues as $issue) {
                $lines[] = '- ' . $issue;
            }
            if ($check->issues === []) {
                $lines[] = 'None.';
            }
            $lines[] = '';
            $lines[] = '### Scores without removed questions';
            $lines[] = '';
            $lines[] = '| # | Team | Score |';
            $lines[] = '|---|------|-------|';
            foreach ($check->scores as $index => $score) {
                $lines[] = '| ' . ($index + 1) . ' | ' . str_replace('|', '\\|', $score->teamName) . ' | ' . $score->score . ' |';
            }
            $lines[] = '';
        }

        if (file_put_contents($path, implode("\n", $lines)) === false) {
            throw new RuntimeException('Cannot write the report to ' . $path);
        }
    }
}
