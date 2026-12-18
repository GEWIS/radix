<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261218175457 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the studentNumber field to the member table to allow for exports for renewal verification.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE member ADD studentNumber VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Member DROP studentNumber');
    }
}
