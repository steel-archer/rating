<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120004 extends AbstractMigration
{
    /**
     * U+02BC, U+2019, U+2018, U+0060, U+00B4 and U+02C8.
     */
    private const string APOSTROPHE_VARIANTS = "[\u{02BC}\u{2019}\u{2018}\u{0060}\u{00B4}\u{02C8}]";

    public function getDescription(): string
    {
        return 'Store the names of countries with one kind of apostrophe';
    }

    public function up(Schema $schema): void
    {
        // Names are unique, so a second spelling of the same name is left as it is.
        $this->addSql("
            UPDATE IGNORE common_country
            SET name = REGEXP_REPLACE(name, :variants, '''')
            WHERE name REGEXP :variants
        ", ['variants' => self::APOSTROPHE_VARIANTS]);
    }

    public function down(Schema $schema): void
    {
        // The original characters are not kept.
    }
}
