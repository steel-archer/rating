<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120007 extends AbstractMigration
{
    /**
     * U+02BC, U+2019, U+2018, U+0060, U+00B4 and U+02C8.
     */
    private const string APOSTROPHE_VARIANTS = "[\u{02BC}\u{2019}\u{2018}\u{0060}\u{00B4}\u{02C8}]";

    public function getDescription(): string
    {
        return 'Store the names in player claims with one kind of apostrophe';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            UPDATE common_player_claim
            SET last_name = REGEXP_REPLACE(last_name, :variants, ''''),
                first_name = REGEXP_REPLACE(first_name, :variants, ''''),
                patronymic = REGEXP_REPLACE(patronymic, :variants, ''''),
                town_name = REGEXP_REPLACE(town_name, :variants, '''')
            WHERE last_name REGEXP :variants
                OR first_name REGEXP :variants
                OR patronymic REGEXP :variants
                OR town_name REGEXP :variants
        ", ['variants' => self::APOSTROPHE_VARIANTS]);
    }

    public function down(Schema $schema): void
    {
        // The original characters are not kept.
    }
}
