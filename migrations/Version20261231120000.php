<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the package download log when the file is deleted: '
            . 'link classic_tournament_document_download to the tournament';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            ALTER TABLE classic_tournament_document_download
                DROP FOREIGN KEY FK_tdd_document,
                ADD tournament_id INT DEFAULT NULL AFTER id,
                MODIFY document_id INT DEFAULT NULL
        ');

        $this->addSql('
            UPDATE classic_tournament_document_download download
            INNER JOIN classic_tournament_document document ON document.id = download.document_id
            SET download.tournament_id = document.tournament_id
        ');

        $this->addSql('
            ALTER TABLE classic_tournament_document_download
                MODIFY tournament_id INT NOT NULL,
                ADD INDEX IDX_tdd_tournament (tournament_id),
                ADD CONSTRAINT FK_tdd_tournament
                    FOREIGN KEY (tournament_id) REFERENCES classic_tournament (id),
                ADD CONSTRAINT FK_tdd_document
                    FOREIGN KEY (document_id) REFERENCES classic_tournament_document (id) ON DELETE SET NULL
        ');
    }

    public function down(Schema $schema): void
    {
        // The old schema has no place for the log of a deleted file.
        $this->addSql('
            DELETE FROM classic_tournament_document_download
            WHERE document_id IS NULL
        ');

        $this->addSql('
            ALTER TABLE classic_tournament_document_download
                DROP FOREIGN KEY FK_tdd_document,
                DROP FOREIGN KEY FK_tdd_tournament
        ');

        $this->addSql('
            ALTER TABLE classic_tournament_document_download
                DROP INDEX IDX_tdd_tournament,
                DROP COLUMN tournament_id,
                MODIFY document_id INT NOT NULL,
                ADD CONSTRAINT FK_tdd_document
                    FOREIGN KEY (document_id) REFERENCES classic_tournament_document (id)
        ');
    }
}
