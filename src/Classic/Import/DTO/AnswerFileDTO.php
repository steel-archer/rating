<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * Content of an answers file: the answers by team and the problems met while reading.
 */
final readonly class AnswerFileDTO
{
    /**
     * @param list<TeamAnswersDTO> $teams
     * @param list<string>         $problems
     */
    public function __construct(
        public array $teams,
        public array $problems,
    ) {
    }
}
