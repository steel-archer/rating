<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add classic_tournament.removed_questions for the questions removed by accepted appeals';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            ALTER TABLE classic_tournament
                ADD removed_questions JSON DEFAULT NULL
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('
            ALTER TABLE classic_tournament
                DROP COLUMN removed_questions
        ');
    }
}
