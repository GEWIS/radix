<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261231111651 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Renames the EdDSA external application signature to Ed25519, the algorithm name the JWT library signs with.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE ExternalApp SET signature = 'Ed25519' WHERE signature = 'EdDSA'");
        $this->addSql("ALTER TABLE ExternalApp ALTER signature SET DEFAULT 'Ed25519'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE ExternalApp SET signature = 'EdDSA' WHERE signature = 'Ed25519'");
        $this->addSql("ALTER TABLE ExternalApp ALTER signature SET DEFAULT 'EdDSA'");
    }
}
