<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A team in a tournament: the score, every answer and the squad (empty when the squad is unknown).
 */
final readonly class PlannedSessionTeamDTO
{
    /**
     * @param array<int, bool>              $answers question number => correct
     * @param list<int>                     $removedQuestions questions removed for this team only (the tournament may remove more)
     * @param string|null                   $oneTimeName      the name the team played under in this tournament only
     * @param list<PlannedSquadMemberDTO>   $members
     */
    public function __construct(
        public string $teamName,
        public int $score,
        public array $answers,
        public array $members,
        public array $removedQuestions = [],
        public ?string $oneTimeName = null,
    ) {
    }
}
