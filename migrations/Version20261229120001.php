<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fill classic_tournament.removed_questions from the accepted appeals';
    }

    public function up(Schema $schema): void
    {
        /*
         * The appeals are the source, not the marks on the answers: the historical import can mark a
         * question as removed for some of the teams only.
         */
        $this->addSql("
            UPDATE classic_tournament tournament
            INNER JOIN (
                SELECT question.tournament_id, JSON_ARRAYAGG(question.question_number) AS removed_questions
                FROM (
                    SELECT DISTINCT session.tournament_id, answer.question_number
                    FROM classic_appeal appeal
                    INNER JOIN classic_tournament_session_team_answer answer
                        ON answer.id = appeal.tournament_session_team_answer_id
                    INNER JOIN classic_tournament_session_team session_team
                        ON session_team.id = answer.tournament_session_team_id
                    INNER JOIN classic_tournament_session session
                        ON session.id = session_team.tournament_session_id
                    WHERE appeal.type = 'remove'
                      AND appeal.status = 'accepted'
                ) question
                GROUP BY question.tournament_id
            ) removed ON removed.tournament_id = tournament.id
            SET tournament.removed_questions = removed.removed_questions
            WHERE tournament.removed_questions IS NULL
        ");
    }

    public function down(Schema $schema): void
    {
        // The column is dropped by the previous migration.
    }
}
