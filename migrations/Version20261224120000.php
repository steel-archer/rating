<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the towns Haifa (Israel) and Dublin (Ireland) for the teams of the historical import';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            INSERT INTO common_town (name, country_id)
            SELECT 'Хайфа', country.id
            FROM common_country country
            WHERE country.name = 'Ізраїль'
              AND NOT EXISTS (
                  SELECT 1
                  FROM common_town town
                  WHERE town.name = 'Хайфа'
                    AND town.country_id = country.id
              )
        ");
        $this->addSql("
            INSERT INTO common_town (name, country_id)
            SELECT 'Дублін', country.id
            FROM common_country country
            WHERE country.name = 'Ірландія'
              AND NOT EXISTS (
                  SELECT 1
                  FROM common_town town
                  WHERE town.name = 'Дублін'
                    AND town.country_id = country.id
              )
        ");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("
            DELETE FROM common_town
            WHERE name IN ('Хайфа', 'Дублін')
        ");
    }
}
