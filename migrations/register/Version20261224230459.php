<?php

declare(strict_types=1);

namespace Register\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261224230459 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the SavedQuery table and sequence. The entity moved to the Association domain, which the application database maps.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP SEQUENCE savedquery_id_seq CASCADE');
        $this->addSql('DROP TABLE savedquery');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE savedquery_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE savedquery (id INT NOT NULL, name VARCHAR(255) NOT NULL, query TEXT NOT NULL, category VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
    }
}
