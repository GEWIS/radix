<?php

declare(strict_types=1);

namespace Register\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215143920 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename subdecision.organtype to bodyType and migrate the stored values to the new wording';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE subdecision RENAME COLUMN organtype TO bodyType');
        // The subdecision discriminator changed from 'organ_regulation' to 'body_regulation'; migrate the stored
        // rows, or Doctrine cannot hydrate them against the mapping.
        $this->addSql('UPDATE subdecision SET type = \'body_regulation\' WHERE type = \'organ_regulation\'');
        // A principal's permissions are stored as a JSON array of backing values, so renaming a backing value has
        // to carry through the stored arrays as well.
        $this->addSql(<<<'SQL'
            UPDATE apiprincipal
            SET permissions = (
                SELECT jsonb_agg(
                    CASE
                        WHEN elem = '"organs_members_read"'::jsonb THEN '"members_bodies_read"'::jsonb
                        WHEN elem = '"organs_functionslist_read"'::jsonb THEN '"bodies_functionslist_read"'::jsonb
                        ELSE elem
                    END
                )::json
                FROM jsonb_array_elements(permissions::jsonb) AS elem
            )
            WHERE permissions IS NOT NULL
              AND (
                permissions::jsonb @> '["organs_members_read"]'::jsonb
                OR permissions::jsonb @> '["organs_functionslist_read"]'::jsonb
              )
            SQL);
        // Saved queries are stored verbatim and may still address the classes the rename replaced, so the swap
        // happens in the stored text. The SubDecision fragment needs no prefix; the top-level one repeats for each
        // prefix form, so a bare class name cannot match text that is not an entity reference.
        $this->addSql(<<<'SQL'
            UPDATE savedquery
            SET query = replace(
                replace(
                    replace(
                        replace(query, 'SubDecision\Organ', 'SubDecision\Body'),
                        'db:Organ', 'db:Body'),
                    'Report\Model\Organ', 'Report\Model\Body'),
                'App\Entity\Association\Organ', 'App\Entity\Association\Body')
            WHERE query LIKE '%Organ%'
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The reverse of the saved-query swap.
        $this->addSql(<<<'SQL'
            UPDATE savedquery
            SET query = replace(
                replace(
                    replace(
                        replace(query, 'SubDecision\Body', 'SubDecision\Organ'),
                        'db:Body', 'db:Organ'),
                    'Report\Model\Body', 'Report\Model\Organ'),
                'App\Entity\Association\Body', 'App\Entity\Association\Organ')
            WHERE query LIKE '%Body%'
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE apiprincipal
            SET permissions = (
                SELECT jsonb_agg(
                    CASE
                        WHEN elem = '"members_bodies_read"'::jsonb THEN '"organs_members_read"'::jsonb
                        WHEN elem = '"bodies_functionslist_read"'::jsonb THEN '"organs_functionslist_read"'::jsonb
                        ELSE elem
                    END
                )::json
                FROM jsonb_array_elements(permissions::jsonb) AS elem
            )
            WHERE permissions IS NOT NULL
              AND (
                permissions::jsonb @> '["members_bodies_read"]'::jsonb
                OR permissions::jsonb @> '["bodies_functionslist_read"]'::jsonb
              )
            SQL);
        $this->addSql('UPDATE subdecision SET type = \'organ_regulation\' WHERE type = \'body_regulation\'');
        $this->addSql('ALTER TABLE subdecision RENAME COLUMN bodyType TO organtype');
    }
}
