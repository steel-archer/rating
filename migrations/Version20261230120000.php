<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create common_player_change, the trail of player values changed by approved claims';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            CREATE TABLE common_player_change (
                id INT AUTO_INCREMENT NOT NULL,
                player_id INT NOT NULL,
                claim_id INT DEFAULT NULL,
                moderator_id INT DEFAULT NULL,
                field VARCHAR(20) NOT NULL,
                old_value VARCHAR(255) DEFAULT NULL,
                new_value VARCHAR(255) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                INDEX IDX_player_change_player (player_id),
                INDEX IDX_player_change_claim (claim_id),
                INDEX IDX_player_change_moderator (moderator_id),
                PRIMARY KEY (id),
                CONSTRAINT FK_player_change_player
                    FOREIGN KEY (player_id) REFERENCES common_player (id) ON DELETE CASCADE,
                CONSTRAINT FK_player_change_claim
                    FOREIGN KEY (claim_id) REFERENCES common_player_claim (id) ON DELETE SET NULL,
                CONSTRAINT FK_player_change_moderator
                    FOREIGN KEY (moderator_id) REFERENCES common_user (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('
            DROP TABLE common_player_change
        ');
    }
}
