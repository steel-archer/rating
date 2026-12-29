<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Take the points for removed questions out of the team scores';
    }

    public function up(Schema $schema): void
    {
        /*
         * Counted from the answers and run before they are corrected, so that a repeated run changes nothing.
         * Two kinds of answers got such a point: those uploaded after the question had been removed, and
         * those the jury accepted after that.
         */
        $this->addSql("
            UPDATE classic_tournament_session_team session_team
            INNER JOIN (
                SELECT
                    answer.tournament_session_team_id,
                    COUNT(*) AS correct_count,
                    SUM(
                        COALESCE(JSON_CONTAINS(tournament.removed_questions, CAST(answer.question_number AS JSON)), 0)
                        OR (
                            answer.is_question_removed = 1
                            AND (COALESCE(answer.dispute_status, '') = 'accepted' OR appeal.id IS NOT NULL)
                        )
                    ) AS removed_count
                FROM classic_tournament_session_team_answer answer
                INNER JOIN classic_tournament_session_team answer_team
                    ON answer_team.id = answer.tournament_session_team_id
                INNER JOIN classic_tournament_session session
                    ON session.id = answer_team.tournament_session_id
                INNER JOIN classic_tournament tournament
                    ON tournament.id = session.tournament_id
                LEFT JOIN classic_appeal appeal
                    ON appeal.tournament_session_team_answer_id = answer.id
                    AND appeal.type = 'accept'
                    AND appeal.status = 'accepted'
                WHERE answer.is_correct = 1
                GROUP BY answer.tournament_session_team_id
                HAVING removed_count > 0
            ) counted ON counted.tournament_session_team_id = session_team.id
            SET session_team.score = counted.correct_count - counted.removed_count
        ");
    }

    public function down(Schema $schema): void
    {
        // The wrong scores are not kept.
    }
}
