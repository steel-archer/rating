<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\DistributedSettingsDTO;
use App\Classic\Import\DTO\RatingMatchDTO;
use App\Classic\Import\DTO\RatingPlayerResolutionDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use RuntimeException;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console report and CSV list of the people of the synchronous tournaments of rating.chgk.info.
 */
final readonly class DistributedReportPrinter
{
    private const int LISTED_LIMIT = 15;

    /**
     * @param list<RatingTournamentDTO> $ratingTournaments
     * @param list<RatingMatchDTO>      $matches
     *
     * @return int number of problems that need a decision
     */
    public function print(
        SymfonyStyle $io,
        DistributedSettingsDTO $settings,
        array $ratingTournaments,
        array $matches,
        RatingPlayerResolutionDTO $players,
    ): int {
        $io->title('Tournaments of rating.chgk.info');
        $rows = [];
        $problems = [];
        foreach ($settings->tournaments as $index => $config) {
            $rows[] = [
                $config->name,
                implode(', ', $config->ratingIds),
                (string) count($ratingTournaments[$index]->teams),
                (string) count($matches[$index]->teams),
                (string) count($matches[$index]->problems),
            ];
            $problems = [...$problems, ...$matches[$index]->problems];
        }
        $io->table(['Tournament', 'Rating ids', 'Teams on the website', 'Teams of the summary table found', 'Problems'], $rows);

        $existing = count(array_filter($players->players, static fn($player): bool => $player->existingId !== null));
        $guessed = array_filter($players->players, static fn($player): bool => $player->guessed);
        $io->definitionList(
            ['People' => (string) count($players->players)],
            ['Matched with the database' => (string) $existing],
            ['To be created (names translated by rules)' => (string) count($guessed)],
            ['Doubles' => (string) count($players->warnings)],
        );

        if ($players->warnings !== []) {
            $io->section('The same person under several rating ids');
            $io->listing(array_slice($players->warnings, 0, self::LISTED_LIMIT));
        }
        $warnings = [];
        foreach ($matches as $match) {
            $warnings = [...$warnings, ...$match->warnings];
        }
        if ($warnings !== []) {
            $io->section('Teams of the summary table that are left out');
            $io->listing($warnings);
        }
        $all = [...$problems, ...$players->problems];
        if ($all !== []) {
            $io->section('Problems that need a decision');
            $io->listing(array_slice($all, 0, self::LISTED_LIMIT * 3));
            if (count($all) > self::LISTED_LIMIT * 3) {
                $io->text('... and ' . (count($all) - self::LISTED_LIMIT * 3) . ' more.');
            }
        }

        return count($all);
    }

    /**
     * @throws RuntimeException
     */
    public function writePlayersReport(string $path, RatingPlayerResolutionDTO $players): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write the report to ' . $path);
        }
        fputcsv($handle, ['rating_id', 'rating_name', 'status', 'player_id', 'last_name', 'first_name', 'patronymic'], ',', '"', '');
        foreach ($players->players as $ratingId => $player) {
            fputcsv(
                $handle,
                [
                    $ratingId,
                    $player->person->fullName(),
                    $player->existingId !== null ? 'database' : ($player->guessed ? 'new, translated' : 'new, confirmed'),
                    $player->existingId ?? '',
                    $player->name->lastName,
                    $player->name->firstName,
                    $player->name->patronymic ?? '',
                ],
                ',',
                '"',
                '',
            );
        }
        fclose($handle);
    }
}
