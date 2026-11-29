<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align season dates (October to end of September) and add season 2026-2027';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            UPDATE common_season
            SET
                started_at = '2025-10-01 00:00:00',
                ended_at = '2026-09-30 23:59:59'
            WHERE name = '2025-2026'
        ");
        $this->addSql("
            INSERT INTO common_season (name, started_at, ended_at)
            SELECT '2026-2027', '2026-10-01 00:00:00', '2027-09-30 23:59:59'
            WHERE NOT EXISTS (
                SELECT 1
                FROM common_season
                WHERE name = '2026-2027'
            )
        ");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("
            DELETE FROM common_season
            WHERE name = '2026-2027'
        ");
    }
}
