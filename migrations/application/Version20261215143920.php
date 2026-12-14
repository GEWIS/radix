<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261215143920 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename the organ-named tables, columns, indexes and constraints to body and migrate the stored values';
    }

    public function up(Schema $schema): void
    {
        // Tables and columns are renamed in place so the rows survive. PostgreSQL folds the unquoted targets to the
        // lowercase the mapping emits. It does not rename the indexes and constraints sitting on them, so those are
        // realigned afterwards to the names the mapping derives from the new column names.
        $this->addSql('ALTER TABLE organ RENAME TO Body');
        $this->addSql('ALTER TABLE organinformation RENAME TO BodyInformation');
        $this->addSql('ALTER TABLE organinformationrevision RENAME TO BodyInformationRevision');
        $this->addSql('ALTER TABLE organinformationrevisioncomment RENAME TO BodyInformationRevisionComment');
        $this->addSql('ALTER TABLE organinformationrevisionlabelassignment RENAME TO bodyinformationrevision_bodylabel');
        $this->addSql('ALTER TABLE organlabel RENAME TO BodyLabel');
        $this->addSql('ALTER TABLE organmember RENAME TO BodyMember');
        $this->addSql('ALTER TABLE organs_subdecisions RENAME TO body_subdecision');
        $this->addSql('ALTER TABLE organsociallink RENAME TO BodySocialLink');
        $this->addSql('ALTER TABLE BodyInformation RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE BodyInformationRevision RENAME COLUMN organinformation_id TO bodyInformation_id');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel RENAME COLUMN organinformationrevision_id TO bodyinformationrevision_id');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel RENAME COLUMN organlabel_id TO bodylabel_id');
        $this->addSql('ALTER TABLE BodyMember RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE body_subdecision RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE activityproposal RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE activityrevision RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE periodproposallimit RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE proposallimit RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE tag RENAME COLUMN organ_id TO body_id');
        $this->addSql('ALTER TABLE subdecision RENAME COLUMN organtype TO bodyType');
        $this->addSql('ALTER INDEX activity_proposal_period_organ RENAME TO IDX_25B61AC4EC8B7ADE9B621D84');
        $this->addSql('ALTER INDEX idx_25b61ac4e4445171 RENAME TO IDX_25B61AC49B621D84');
        $this->addSql('ALTER INDEX idx_f7309b7ae4445171 RENAME TO IDX_F7309B7A9B621D84');
        $this->addSql('ALTER INDEX idx_6177e308e4445171 RENAME TO IDX_46A864C19B621D84');
        $this->addSql('ALTER INDEX idx_6177e308602faffb96f82e1690e0342def6be237dd50eb88 RENAME TO IDX_46A864C1602FAFFB96F82E1690E0342DEF6BE237DD50EB88');
        $this->addSql('ALTER INDEX organ_information_organ_uniq RENAME TO UNIQ_DC2CDFC19B621D84');
        $this->addSql('ALTER INDEX idx_dd810e342796ca52 RENAME TO IDX_DC2CDFC12796CA52');
        $this->addSql('ALTER INDEX idx_dd810e34a892657c RENAME TO IDX_DC2CDFC1A892657C');
        $this->addSql('ALTER INDEX uniq_61242dd581cb52b6 RENAME TO UNIQ_43F9148A81CB52B6');
        $this->addSql('ALTER INDEX uniq_61242dd5d9f966b RENAME TO UNIQ_43F9148AD9F966B');
        $this->addSql('ALTER INDEX idx_61242dd5f675f31b RENAME TO IDX_43F9148AF675F31B');
        $this->addSql('ALTER INDEX idx_61242dd5fd16cee4 RENAME TO IDX_43F9148AFD16CEE4');
        $this->addSql('ALTER INDEX idx_61242dd570574616 RENAME TO IDX_43F9148A70574616');
        $this->addSql('ALTER INDEX idx_61242dd5a19e445f RENAME TO IDX_43F9148AA19E445F');
        $this->addSql('ALTER INDEX idx_61242dd5102dd120 RENAME TO IDX_43F9148A102DD120');
        $this->addSql('ALTER INDEX idx_61242dd5679b608d RENAME TO IDX_43F9148A9F123498');
        $this->addSql('ALTER INDEX idx_61242dd58f2d4199 RENAME TO IDX_43F9148A8F2D4199');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel DROP CONSTRAINT fk_18ba434a6b761011');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel DROP CONSTRAINT fk_18ba434a43c0c70a');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel ADD CONSTRAINT FK_3D1772E2E1FA6B6D FOREIGN KEY (bodyinformationrevision_id) REFERENCES BodyInformationRevision (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel ADD CONSTRAINT FK_3D1772E2AE0777D2 FOREIGN KEY (bodylabel_id) REFERENCES BodyLabel (id) NOT DEFERRABLE');
        $this->addSql('ALTER INDEX idx_18ba434a43c0c70a RENAME TO IDX_3D1772E2E1FA6B6D');
        $this->addSql('ALTER INDEX idx_18ba434a6b761011 RENAME TO IDX_3D1772E2AE0777D2');
        $this->addSql('ALTER INDEX idx_aedb4858f675f31b RENAME TO IDX_236D5B3EF675F31B');
        $this->addSql('ALTER INDEX idx_aedb4858fd16cee4 RENAME TO IDX_236D5B3EFD16CEE4');
        $this->addSql('ALTER INDEX idx_aedb48581dfa7c8f RENAME TO IDX_236D5B3E1DFA7C8F');
        $this->addSql('ALTER INDEX uniq_9e3bd72071179cd6 RENAME TO UNIQ_4536313671179CD6');
        $this->addSql('ALTER INDEX idx_e5cb2c7de4445171 RENAME TO IDX_11C494CA9B621D84');
        $this->addSql('ALTER INDEX idx_e5cb2c7dd665e01d RENAME TO IDX_11C494CAD665E01D');
        $this->addSql('ALTER INDEX idx_3977ff801dfa7c8f RENAME TO IDX_4FD70CC11DFA7C8F');
        $this->addSql('ALTER INDEX period_proposal_limit_period_organ_uniq RENAME TO UNIQ_2F1F4328EC8B7ADE9B621D84');
        $this->addSql('ALTER INDEX idx_2f1f4328e4445171 RENAME TO IDX_2F1F43289B621D84');
        $this->addSql('ALTER INDEX proposal_limit_organ_uniq RENAME TO UNIQ_706DE9F19B621D84');
        $this->addSql('ALTER INDEX tag_organ_uniq RENAME TO UNIQ_3BC4F1637E9E4C8C9B621D84');
        $this->addSql('ALTER INDEX idx_3bc4f163e4445171 RENAME TO IDX_3BC4F1639B621D84');
        // The body tag discriminator changed from 'organ' to 'body'; migrate the existing rows.
        $this->addSql('UPDATE Tag SET dtype = \'body\' WHERE dtype = \'organ\'');
        // The subdecision discriminator changed from 'organ_regulation' to 'body_regulation'; migrate the stored
        // rows, or Doctrine cannot hydrate them against the mapping.
        $this->addSql('UPDATE subdecision SET type = \'body_regulation\' WHERE type = \'organ_regulation\'');
        // The notification type backing value changed with the rename; migrate the stored rows.
        $this->addSql('UPDATE notification SET type = \'body_information_revision_awaiting_review\' WHERE type = \'organ_information_revision_awaiting_review\'');
        // The activity edit trail stores revision field names, and the organising-body field is now named body.
        $this->addSql(<<<'SQL'
            UPDATE activityrevisionedit
            SET changedfields = (
                SELECT jsonb_agg(
                    CASE WHEN elem = '"organ"'::jsonb THEN '"body"'::jsonb ELSE elem END
                )::json
                FROM jsonb_array_elements(changedfields::jsonb) AS elem
            )
            WHERE changedfields::jsonb @> '["organ"]'::jsonb
            SQL);
        // Body image paths carry the storage directory, which the rename moved from organs/images to bodies/images.
        // The files themselves have to be moved on disk with the deployment.
        $this->addSql(<<<'SQL'
            UPDATE bodyinformationrevision
            SET bannersource = replace(bannersource, 'organs/images/', 'bodies/images/'),
                bannerpath = replace(bannerpath, 'organs/images/', 'bodies/images/'),
                logosource = replace(logosource, 'organs/images/', 'bodies/images/'),
                logopath = replace(logopath, 'organs/images/', 'bodies/images/')
            WHERE bannersource LIKE 'organs/images/%'
               OR bannerpath LIKE 'organs/images/%'
               OR logosource LIKE 'organs/images/%'
               OR logopath LIKE 'organs/images/%'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE bodyinformationrevision
            SET bannersource = replace(bannersource, 'bodies/images/', 'organs/images/'),
                bannerpath = replace(bannerpath, 'bodies/images/', 'organs/images/'),
                logosource = replace(logosource, 'bodies/images/', 'organs/images/'),
                logopath = replace(logopath, 'bodies/images/', 'organs/images/')
            WHERE bannersource LIKE 'bodies/images/%'
               OR bannerpath LIKE 'bodies/images/%'
               OR logosource LIKE 'bodies/images/%'
               OR logopath LIKE 'bodies/images/%'
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE activityrevisionedit
            SET changedfields = (
                SELECT jsonb_agg(
                    CASE WHEN elem = '"body"'::jsonb THEN '"organ"'::jsonb ELSE elem END
                )::json
                FROM jsonb_array_elements(changedfields::jsonb) AS elem
            )
            WHERE changedfields::jsonb @> '["body"]'::jsonb
            SQL);
        $this->addSql('UPDATE notification SET type = \'organ_information_revision_awaiting_review\' WHERE type = \'body_information_revision_awaiting_review\'');
        $this->addSql('UPDATE subdecision SET type = \'organ_regulation\' WHERE type = \'body_regulation\'');
        $this->addSql('UPDATE Tag SET dtype = \'organ\' WHERE dtype = \'body\'');
        $this->addSql('ALTER INDEX idx_25b61ac49b621d84 RENAME TO idx_25b61ac4e4445171');
        $this->addSql('ALTER INDEX idx_25b61ac4ec8b7ade9b621d84 RENAME TO activity_proposal_period_organ');
        $this->addSql('ALTER INDEX idx_f7309b7a9b621d84 RENAME TO idx_f7309b7ae4445171');
        $this->addSql('ALTER INDEX idx_46a864c19b621d84 RENAME TO idx_6177e308e4445171');
        $this->addSql('ALTER INDEX idx_46a864c1602faffb96f82e1690e0342def6be237dd50eb88 RENAME TO idx_6177e308602faffb96f82e1690e0342def6be237dd50eb88');
        $this->addSql('ALTER INDEX idx_dc2cdfc12796ca52 RENAME TO idx_dd810e342796ca52');
        $this->addSql('ALTER INDEX uniq_dc2cdfc19b621d84 RENAME TO organ_information_organ_uniq');
        $this->addSql('ALTER INDEX idx_dc2cdfc1a892657c RENAME TO idx_dd810e34a892657c');
        $this->addSql('ALTER INDEX idx_43f9148a102dd120 RENAME TO idx_61242dd5102dd120');
        $this->addSql('ALTER INDEX idx_43f9148a70574616 RENAME TO idx_61242dd570574616');
        $this->addSql('ALTER INDEX idx_43f9148afd16cee4 RENAME TO idx_61242dd5fd16cee4');
        $this->addSql('ALTER INDEX uniq_43f9148ad9f966b RENAME TO uniq_61242dd5d9f966b');
        $this->addSql('ALTER INDEX idx_43f9148af675f31b RENAME TO idx_61242dd5f675f31b');
        $this->addSql('ALTER INDEX idx_43f9148a9f123498 RENAME TO idx_61242dd5679b608d');
        $this->addSql('ALTER INDEX idx_43f9148a8f2d4199 RENAME TO idx_61242dd58f2d4199');
        $this->addSql('ALTER INDEX idx_43f9148aa19e445f RENAME TO idx_61242dd5a19e445f');
        $this->addSql('ALTER INDEX uniq_43f9148a81cb52b6 RENAME TO uniq_61242dd581cb52b6');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel DROP CONSTRAINT FK_3D1772E2E1FA6B6D');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel DROP CONSTRAINT FK_3D1772E2AE0777D2');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel ADD CONSTRAINT fk_18ba434a6b761011 FOREIGN KEY (bodylabel_id) REFERENCES bodylabel (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel ADD CONSTRAINT fk_18ba434a43c0c70a FOREIGN KEY (bodyinformationrevision_id) REFERENCES bodyinformationrevision (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER INDEX idx_3d1772e2ae0777d2 RENAME TO idx_18ba434a6b761011');
        $this->addSql('ALTER INDEX idx_3d1772e2e1fa6b6d RENAME TO idx_18ba434a43c0c70a');
        $this->addSql('ALTER INDEX idx_236d5b3ef675f31b RENAME TO idx_aedb4858f675f31b');
        $this->addSql('ALTER INDEX idx_236d5b3efd16cee4 RENAME TO idx_aedb4858fd16cee4');
        $this->addSql('ALTER INDEX idx_236d5b3e1dfa7c8f RENAME TO idx_aedb48581dfa7c8f');
        $this->addSql('ALTER INDEX uniq_4536313671179cd6 RENAME TO uniq_9e3bd72071179cd6');
        $this->addSql('ALTER INDEX idx_11c494ca9b621d84 RENAME TO idx_e5cb2c7de4445171');
        $this->addSql('ALTER INDEX idx_11c494cad665e01d RENAME TO idx_e5cb2c7dd665e01d');
        $this->addSql('ALTER INDEX idx_4fd70cc11dfa7c8f RENAME TO idx_3977ff801dfa7c8f');
        $this->addSql('ALTER INDEX uniq_2f1f4328ec8b7ade9b621d84 RENAME TO period_proposal_limit_period_organ_uniq');
        $this->addSql('ALTER INDEX idx_2f1f43289b621d84 RENAME TO idx_2f1f4328e4445171');
        $this->addSql('ALTER INDEX uniq_706de9f19b621d84 RENAME TO proposal_limit_organ_uniq');
        $this->addSql('ALTER INDEX uniq_3bc4f1637e9e4c8c9b621d84 RENAME TO tag_organ_uniq');
        $this->addSql('ALTER INDEX idx_3bc4f1639b621d84 RENAME TO idx_3bc4f163e4445171');
        // The reverse of the table and column renames: columns first, while the tables still carry their body names.
        $this->addSql('ALTER TABLE subdecision RENAME COLUMN bodyType TO organtype');
        $this->addSql('ALTER TABLE tag RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE proposallimit RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE periodproposallimit RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE activityrevision RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE activityproposal RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE body_subdecision RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE BodyMember RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel RENAME COLUMN bodylabel_id TO organlabel_id');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel RENAME COLUMN bodyinformationrevision_id TO organinformationrevision_id');
        $this->addSql('ALTER TABLE BodyInformationRevision RENAME COLUMN bodyInformation_id TO organinformation_id');
        $this->addSql('ALTER TABLE BodyInformation RENAME COLUMN body_id TO organ_id');
        $this->addSql('ALTER TABLE BodySocialLink RENAME TO organsociallink');
        $this->addSql('ALTER TABLE body_subdecision RENAME TO organs_subdecisions');
        $this->addSql('ALTER TABLE BodyMember RENAME TO organmember');
        $this->addSql('ALTER TABLE BodyLabel RENAME TO organlabel');
        $this->addSql('ALTER TABLE bodyinformationrevision_bodylabel RENAME TO organinformationrevisionlabelassignment');
        $this->addSql('ALTER TABLE BodyInformationRevisionComment RENAME TO organinformationrevisioncomment');
        $this->addSql('ALTER TABLE BodyInformationRevision RENAME TO organinformationrevision');
        $this->addSql('ALTER TABLE BodyInformation RENAME TO organinformation');
        $this->addSql('ALTER TABLE Body RENAME TO organ');
    }
}
