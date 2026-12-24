<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Everything read from the import directory that does not depend on the database.
 */
final readonly class ImportSourcesDTO
{
    /**
     * @param list<TournamentFilesDTO> $tournaments
     * @param list<PersonMentionDTO>   $mentions
     */
    public function __construct(
        public array $tournaments,
        public TeamResolutionDTO $teams,
        public array $mentions,
    ) {
    }
}
