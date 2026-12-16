<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216110039 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Delete the security log rows recorded by the register network restriction';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DELETE FROM securitylog WHERE event = \'register_access_refused\'');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'The deleted rows cannot be restored.',
        );
    }
}
