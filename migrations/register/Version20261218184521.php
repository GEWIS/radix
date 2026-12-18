<?php

declare(strict_types=1);

namespace Register\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261218184521 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the Mailman integration: drop the mailmanmailinglist table, the mailinglist mailmanid column, the Mailman configuration items and the audit entries Mailman\'s sync wrote.';
    }

    public function up(Schema $schema): void
    {
        // The namespace and origin columns map enums that no longer have their Mailman cases: rows storing a
        // removed case would fail to load, so both go with it.
        $this->addSql(<<<'SQL'
            DELETE FROM configitem WHERE namespace = 'database_mailman'
        SQL);
        $this->addSql(<<<'SQL'
            DELETE FROM auditentry WHERE origin = 'sync_mailman'
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mailinglist DROP CONSTRAINT fk_fd864c3afd6980d2
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX uniq_fd864c3afd6980d2
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mailinglist DROP mailmanid
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mailmanmailinglist
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE mailmanmailinglist (id VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, lastseen TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, lastcheck TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mailinglist ADD mailmanid VARCHAR(255) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_fd864c3afd6980d2 ON mailinglist (mailmanid)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mailinglist ADD CONSTRAINT fk_fd864c3afd6980d2 FOREIGN KEY (mailmanid) REFERENCES mailmanmailinglist (id) NOT DEFERRABLE INITIALLY IMMEDIATE
        SQL);
    }
}
