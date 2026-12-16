<?php

declare(strict_types=1);

namespace Register\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261215212736 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the ApiPrincipal table and sequence. The entity moved to the User domain, which the application database maps.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP SEQUENCE apiprincipal_id_seq CASCADE');
        $this->addSql('DROP TABLE apiprincipal');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE apiprincipal_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE apiprincipal (id INT NOT NULL, description VARCHAR(255) DEFAULT NULL, permissions JSON DEFAULT NULL, createdat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updatedat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, tokenhash VARCHAR(64) NOT NULL, tokenhint VARCHAR(5) NOT NULL, lastusedat DATE DEFAULT NULL, expiresat DATE DEFAULT NULL, revokedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX apiprincipal_token_hash_unique_idx ON apiprincipal (tokenhash)');
    }
}
