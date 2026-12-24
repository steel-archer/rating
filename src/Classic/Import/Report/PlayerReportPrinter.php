<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\GuessedOrderDTO;
use App\Classic\Import\DTO\PlayerDecisionDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\DTO\ResolvedPlayerDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console report about the people of the import dry run.
 */
final readonly class PlayerReportPrinter
{
    public function __construct(private ImportTextNormalizer $normalizer)
    {
    }

    /**
     * @return int number of items that need a decision
     */
    public function print(SymfonyStyle $io, PlayerResolutionDTO $resolution): int
    {
        $io->title('[DRY RUN] People');

        $matched = count(array_filter(
            $resolution->players,
            static fn(ResolvedPlayerDTO $player): bool => $player->existingId !== null,
        ));

        $io->definitionList(
            ['Mentions in the sources' => (string) $resolution->mentionCount],
            ['People' => (string) count($resolution->players)],
            ['Matched with the database' => (string) $matched],
            ['To be created' => (string) (count($resolution->players) - $matched)],
            ['Order of words guessed by endings' => (string) count($resolution->guessedOrders)],
            ['To decide' => (string) count($resolution->decisions)],
        );

        if ($resolution->decisions !== []) {
            $io->section('People that need a decision');
            $io->table(
                ['Reason', 'Written as', 'Teams', 'Looks like'],
                array_map(
                    static fn(PlayerDecisionDTO $decision): array => [
                        $decision->reason->value,
                        $decision->sourceName,
                        implode(' | ', $decision->teams),
                        implode(' | ', $decision->candidates),
                    ],
                    $resolution->decisions,
                ),
            );

            $io->note('Answer these questions with: php bin/console app:import:resolve-players');
        }

        if ($resolution->guessedOrders !== []) {
            $io->section('Order of words guessed by endings (the dialog app:import:resolve-players can confirm them)');
            $io->table(
                ['Written as', 'Last name', 'First name'],
                array_map(
                    static fn(GuessedOrderDTO $guessed): array => [
                        $guessed->sourceName,
                        $guessed->name->lastName,
                        $guessed->name->firstName,
                    ],
                    $resolution->guessedOrders,
                ),
            );
        }

        return count($resolution->decisions);
    }

    /**
     * Lists the people whose name or any written spelling contains the text (all people for an empty text).
     * Case, spaces and the kind of apostrophe do not matter.
     */
    public function printPeople(SymfonyStyle $io, PlayerResolutionDTO $resolution, string $query): void
    {
        $needle = $this->normalizer->nameKey($query);
        $rows = [];
        foreach ($resolution->players as $player) {
            $haystack = $this->normalizer->nameKey(
                $player->name->fullName() . ' ' . implode(' ', $player->spellings),
            );
            if ($needle !== '' && !str_contains($haystack, $needle)) {
                continue;
            }

            $rows[] = [
                $player->name->lastName,
                $player->name->firstName,
                $player->name->patronymic ?? '',
                $player->existingId === null ? 'ні' : 'так',
                (string) $player->mentionCount,
                implode(' | ', $player->spellings),
                implode(', ', $player->teams),
            ];
        }

        $io->title('[DRY RUN] People' . ($query === '' ? '' : ' matching "' . $query . '"'));
        $io->table(['Last name', 'First name', 'Patronymic', 'In database', 'Mentions', 'Written as', 'Teams'], $rows);
    }
}
