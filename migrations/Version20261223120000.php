<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create pseudo-town "Збірна" (team of players from different towns) linked to Ukraine';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            INSERT INTO common_town (name, country_id)
            SELECT 'Збірна', id
            FROM common_country
            WHERE name = 'Україна'
            LIMIT 1
        ");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("
            DELETE FROM common_town
            WHERE name = 'Збірна'
        ");
    }
}
