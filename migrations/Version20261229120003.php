<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the answers to removed questions that were uploaded or accepted after the removal';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            UPDATE classic_tournament_session_team_answer answer
            INNER JOIN classic_tournament_session_team session_team
                ON session_team.id = answer.tournament_session_team_id
            INNER JOIN classic_tournament_session session
                ON session.id = session_team.tournament_session_id
            INNER JOIN classic_tournament tournament
                ON tournament.id = session.tournament_id
            LEFT JOIN classic_appeal appeal
                ON appeal.tournament_session_team_answer_id = answer.id
                AND appeal.type = 'accept'
                AND appeal.status = 'accepted'
            SET answer.is_question_removed = 1,
                answer.is_correct = 0
            WHERE (
                    JSON_CONTAINS(tournament.removed_questions, CAST(answer.question_number AS JSON))
                    AND (answer.is_question_removed = 0 OR answer.is_correct = 1)
                )
                OR (
                    answer.is_question_removed = 1
                    AND answer.is_correct = 1
                    AND (answer.dispute_status = 'accepted' OR appeal.id IS NOT NULL)
                )
        ");
    }

    public function down(Schema $schema): void
    {
        // The wrong marks are not kept.
    }
}
