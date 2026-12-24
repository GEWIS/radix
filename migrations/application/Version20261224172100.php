<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261224172100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the selected theme and unlocked special themes to user settings.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE UserSettings ADD theme VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE UserSettings ADD unlockedThemes JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE UserSettings DROP theme');
        $this->addSql('ALTER TABLE UserSettings DROP unlockedThemes');
    }
}
