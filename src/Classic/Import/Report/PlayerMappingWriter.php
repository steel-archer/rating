<?php

declare(strict_types=1);

namespace App\Classic\Import\Report;

use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Source\PlayerMappingReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use RuntimeException;
use UnexpectedValueException;

/**
 * Saves the decisions of the project owner into player-mapping.csv. New decisions
 * replace older ones for the same written name (and team); other rows stay.
 */
final readonly class PlayerMappingWriter
{
    private const array HEADER = ['source_name', 'team', 'player_id', 'last_name', 'first_name', 'patronymic'];

    public function __construct(
        private PlayerMappingReader $reader,
        private ImportTextNormalizer $normalizer,
    ) {
    }

    /**
     * @param list<PlayerMappingDTO> $newMappings
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function save(string $path, array $newMappings): void
    {
        $rows = [];
        foreach ([...$this->reader->read($path), ...$newMappings] as $mapping) {
            $rows[$this->key($mapping)] = $mapping;
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write ' . $path);
        }

        try {
            fputcsv($handle, self::HEADER, ',', '"', '');
            foreach ($rows as $mapping) {
                fputcsv(
                    $handle,
                    [
                        $mapping->sourceName,
                        $mapping->teamName ?? '',
                        $mapping->playerId === null ? 'new' : (string) $mapping->playerId,
                        $mapping->name->lastName ?? '',
                        $mapping->name->firstName ?? '',
                        $mapping->name->patronymic ?? '',
                    ],
                    ',',
                    '"',
                    '',
                );
            }
        } finally {
            fclose($handle);
        }
    }

    private function key(PlayerMappingDTO $mapping): string
    {
        return $this->normalizer->nameKey($mapping->sourceName) . '|'
            . ($mapping->teamName === null ? '' : $this->normalizer->teamKey($mapping->teamName));
    }
}
