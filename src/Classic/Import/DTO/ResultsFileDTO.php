<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Content of a results sheet: the rows and the problems met while reading.
 */
final readonly class ResultsFileDTO
{
    /**
     * @param list<TeamResultDTO> $teams
     * @param list<string>        $problems
     */
    public function __construct(
        public array $teams,
        public array $problems,
    ) {
    }
}
