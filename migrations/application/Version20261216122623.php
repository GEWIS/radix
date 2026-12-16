<?php

declare(strict_types=1);

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * phpcs:disable Generic.Files.LineLength.TooLong
 * phpcs:disable SlevomatCodingStandard.Functions.RequireMultiLineCall.RequiredMultiLineCall
 */
final class Version20261216122623 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Removes the company accounts: the CompanyUser and CompanyUserInvite tables, the columns that pointed'
            . ' at them from companies, revisions, comments, edit locks, notifications, password resets and audit'
            . ' logs, and the banner proposal. Rows whose recorded event, verb, role or notification type no longer'
            . ' has an enum case are deleted first, so nothing hydrates against a case that is gone.';
    }

    public function up(Schema $schema): void
    {
        // Rows recording something that no longer has a case in its enum: delete them before the schema drops the
        // columns and shrinks the verb column around them.
        $this->addSql("DELETE FROM companyauditlog WHERE verb IN ('representative_invited', 'invite_resent', 'invite_revoked', 'representative_joined', 'representative_disabled', 'representative_enabled', 'representative_removed', 'primary_contact_changed', 'banner_proposed', 'banner_approved', 'banner_rejected', 'highlight_selection_changed')");
        $this->addSql("DELETE FROM notification WHERE type = 'company_banner_awaiting_review'");
        $this->addSql("DELETE FROM securitylog WHERE event = 'company_access_revoked'");
        $this->addSql("DELETE FROM userrole WHERE role = 'ROLE_COMPANY_USER'");
        $this->addSql("DELETE FROM passwordreset WHERE usertype = 'company_user'");
        $this->addSql('ALTER TABLE passwordreset DROP usertype');
        $this->addSql("DELETE FROM session WHERE firewallname = 'company'");
        $this->addSql("DELETE FROM knowndevice WHERE firewallname = 'company'");
        $this->addSql("DELETE FROM knowndevicetoken WHERE firewallname = 'company'");
        $this->addSql('ALTER TABLE activityrevision DROP CONSTRAINT fk_f7309b7a102dd120');
        $this->addSql('ALTER TABLE activityrevision DROP CONSTRAINT fk_f7309b7afd16cee4');
        $this->addSql('DROP INDEX idx_f7309b7afd16cee4');
        $this->addSql('DROP INDEX idx_f7309b7a102dd120');
        $this->addSql('ALTER TABLE activityrevision DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE activityrevision DROP lasteditedbycompanyuser_id');
        $this->addSql('ALTER TABLE activityrevisioncomment DROP CONSTRAINT fk_dee0948dfd16cee4');
        $this->addSql('DROP INDEX idx_dee0948dfd16cee4');
        $this->addSql('ALTER TABLE activityrevisioncomment DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE bodyinformationrevision DROP CONSTRAINT fk_61242dd5fd16cee4');
        $this->addSql('ALTER TABLE bodyinformationrevision DROP CONSTRAINT fk_61242dd5102dd120');
        $this->addSql('DROP INDEX idx_43f9148afd16cee4');
        $this->addSql('DROP INDEX idx_43f9148a102dd120');
        $this->addSql('ALTER TABLE bodyinformationrevision DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE bodyinformationrevision DROP lasteditedbycompanyuser_id');
        $this->addSql('ALTER TABLE bodyinformationrevisioncomment DROP CONSTRAINT fk_aedb4858fd16cee4');
        $this->addSql('DROP INDEX idx_236d5b3efd16cee4');
        $this->addSql('ALTER TABLE bodyinformationrevisioncomment DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE company DROP CONSTRAINT fk_800230d32ffb3a60');
        $this->addSql('DROP INDEX idx_800230d32ffb3a60');
        $this->addSql('ALTER TABLE company DROP primarycontact_id');
        $this->addSql('ALTER TABLE companyauditlog DROP CONSTRAINT fk_49b3bf2eb3c28e59');
        $this->addSql('DROP INDEX idx_49b3bf2eb3c28e59');
        $this->addSql('ALTER TABLE companyauditlog DROP actorcompanyuser');
        $this->addSql('ALTER TABLE companyauditlog ALTER verb TYPE VARCHAR(15)');
        $this->addSql('ALTER TABLE companypackage DROP CONSTRAINT fk_181da5271e68ba3b');
        $this->addSql('DROP INDEX idx_181da5271e68ba3b');
        $this->addSql('ALTER TABLE companypackage DROP pendingimage');
        $this->addSql('ALTER TABLE companypackage DROP pendingimagesubmittedat');
        $this->addSql('ALTER TABLE companypackage DROP pendingimagesubmittedby_id');
        $this->addSql('ALTER TABLE companyrevision DROP CONSTRAINT fk_48cab2ae102dd120');
        $this->addSql('ALTER TABLE companyrevision DROP CONSTRAINT fk_48cab2aefd16cee4');
        $this->addSql('DROP INDEX idx_48cab2ae102dd120');
        $this->addSql('DROP INDEX idx_48cab2aefd16cee4');
        $this->addSql('ALTER TABLE companyrevision DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE companyrevision DROP lasteditedbycompanyuser_id');
        $this->addSql('ALTER TABLE companyrevisioncomment DROP CONSTRAINT fk_e65af115fd16cee4');
        $this->addSql('DROP INDEX idx_e65af115fd16cee4');
        $this->addSql('ALTER TABLE companyrevisioncomment DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE editlock DROP CONSTRAINT fk_5ef688a7b7c41e8');
        $this->addSql('DROP INDEX idx_5ef688a7b7c41e8');
        $this->addSql('ALTER TABLE editlock DROP lockedbycompanyuser_id');
        $this->addSql('ALTER TABLE notification DROP CONSTRAINT fk_a765ad32f9eed134');
        $this->addSql('DROP INDEX idx_a765ad32f9eed134');
        $this->addSql('ALTER TABLE notification DROP recipientcompanyuser');
        $this->addSql('ALTER TABLE passwordreset DROP CONSTRAINT fk_ed52acecac7f69ff');
        $this->addSql('DROP INDEX idx_ed52acecac7f69ff');
        $this->addSql('ALTER TABLE passwordreset DROP companyuser_id');
        $this->addSql('ALTER TABLE pollrevision DROP CONSTRAINT fk_439c020fd16cee4');
        $this->addSql('ALTER TABLE pollrevision DROP CONSTRAINT fk_439c020102dd120');
        $this->addSql('DROP INDEX idx_439c020fd16cee4');
        $this->addSql('DROP INDEX idx_439c020102dd120');
        $this->addSql('ALTER TABLE pollrevision DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE pollrevision DROP lasteditedbycompanyuser_id');
        $this->addSql('ALTER TABLE pollrevisioncomment DROP CONSTRAINT fk_a6cf0178fd16cee4');
        $this->addSql('DROP INDEX idx_a6cf0178fd16cee4');
        $this->addSql('ALTER TABLE pollrevisioncomment DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE vacancyrevision DROP CONSTRAINT fk_ffe914bf102dd120');
        $this->addSql('ALTER TABLE vacancyrevision DROP CONSTRAINT fk_ffe914bffd16cee4');
        $this->addSql('DROP INDEX idx_ffe914bf102dd120');
        $this->addSql('DROP INDEX idx_ffe914bffd16cee4');
        $this->addSql('ALTER TABLE vacancyrevision DROP authorcompanyuser_id');
        $this->addSql('ALTER TABLE vacancyrevision DROP lasteditedbycompanyuser_id');
        $this->addSql('ALTER TABLE vacancyrevisioncomment DROP CONSTRAINT fk_ee72b76bfd16cee4');
        $this->addSql('DROP INDEX idx_ee72b76bfd16cee4');
        $this->addSql('ALTER TABLE vacancyrevisioncomment DROP authorcompanyuser_id');
        // Last, now that nothing points at them any more.
        $this->addSql('DROP TABLE companyuser');
        $this->addSql('DROP TABLE companyuserinvite');
    }

    public function down(Schema $schema): void
    {
                $this->addSql('CREATE TABLE companyuser (email VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, password VARCHAR(255) NOT NULL, disabledat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, passwordchangedon TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, forcereloginat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, totpsecret TEXT DEFAULT NULL, backupcodes TEXT DEFAULT NULL, id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, createdat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updatedat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, company_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX company_user_email_uniq ON companyuser (email)');
        $this->addSql('CREATE INDEX idx_e2a56b32979b1ad6 ON companyuser (company_id)');
        $this->addSql('CREATE TABLE companyuserinvite (email VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL, id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, selector VARCHAR(255) NOT NULL, hashedtoken VARCHAR(255) NOT NULL, expiresat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, createdat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updatedat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, company_id INT NOT NULL, invitedby INT DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_company_user_invite_selector ON companyuserinvite (selector)');
        $this->addSql('CREATE INDEX idx_b7cd18e2d709ec86 ON companyuserinvite (invitedby)');
        $this->addSql('CREATE UNIQUE INDEX company_user_invite_email_uniq ON companyuserinvite (email)');
        $this->addSql('CREATE INDEX idx_b7cd18e2979b1ad6 ON companyuserinvite (company_id)');
        $this->addSql('ALTER TABLE companyuser ADD CONSTRAINT fk_e2a56b32979b1ad6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE companyuserinvite ADD CONSTRAINT fk_b7cd18e2979b1ad6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE companyuserinvite ADD CONSTRAINT fk_b7cd18e2d709ec86 FOREIGN KEY (invitedby) REFERENCES "User" (lidnr) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE ActivityRevision ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE ActivityRevision ADD lasteditedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE ActivityRevision ADD CONSTRAINT fk_f7309b7a102dd120 FOREIGN KEY (lasteditedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE ActivityRevision ADD CONSTRAINT fk_f7309b7afd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_f7309b7afd16cee4 ON ActivityRevision (authorcompanyuser_id)');
        $this->addSql('CREATE INDEX idx_f7309b7a102dd120 ON ActivityRevision (lasteditedbycompanyuser_id)');
        $this->addSql('ALTER TABLE ActivityRevisionComment ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE ActivityRevisionComment ADD CONSTRAINT fk_dee0948dfd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_dee0948dfd16cee4 ON ActivityRevisionComment (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE BodyInformationRevision ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE BodyInformationRevision ADD lasteditedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE BodyInformationRevision ADD CONSTRAINT fk_61242dd5fd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE BodyInformationRevision ADD CONSTRAINT fk_61242dd5102dd120 FOREIGN KEY (lasteditedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_43f9148afd16cee4 ON BodyInformationRevision (authorcompanyuser_id)');
        $this->addSql('CREATE INDEX idx_43f9148a102dd120 ON BodyInformationRevision (lasteditedbycompanyuser_id)');
        $this->addSql('ALTER TABLE BodyInformationRevisionComment ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE BodyInformationRevisionComment ADD CONSTRAINT fk_aedb4858fd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_236d5b3efd16cee4 ON BodyInformationRevisionComment (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE Company ADD primarycontact_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE Company ADD CONSTRAINT fk_800230d32ffb3a60 FOREIGN KEY (primarycontact_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_800230d32ffb3a60 ON Company (primarycontact_id)');
        $this->addSql('ALTER TABLE CompanyAuditLog ADD actorcompanyuser INT DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyAuditLog ALTER verb TYPE VARCHAR(27)');
        $this->addSql('ALTER TABLE CompanyAuditLog ADD CONSTRAINT fk_49b3bf2eb3c28e59 FOREIGN KEY (actorcompanyuser) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_49b3bf2eb3c28e59 ON CompanyAuditLog (actorcompanyuser)');
        $this->addSql('ALTER TABLE CompanyPackage ADD pendingimage VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyPackage ADD pendingimagesubmittedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyPackage ADD pendingimagesubmittedby_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyPackage ADD CONSTRAINT fk_181da5271e68ba3b FOREIGN KEY (pendingimagesubmittedby_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_181da5271e68ba3b ON CompanyPackage (pendingimagesubmittedby_id)');
        $this->addSql('ALTER TABLE CompanyRevision ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyRevision ADD lasteditedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyRevision ADD CONSTRAINT fk_48cab2ae102dd120 FOREIGN KEY (lasteditedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE CompanyRevision ADD CONSTRAINT fk_48cab2aefd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_48cab2ae102dd120 ON CompanyRevision (lasteditedbycompanyuser_id)');
        $this->addSql('CREATE INDEX idx_48cab2aefd16cee4 ON CompanyRevision (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE CompanyRevisionComment ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE CompanyRevisionComment ADD CONSTRAINT fk_e65af115fd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_e65af115fd16cee4 ON CompanyRevisionComment (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE EditLock ADD lockedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE EditLock ADD CONSTRAINT fk_5ef688a7b7c41e8 FOREIGN KEY (lockedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_5ef688a7b7c41e8 ON EditLock (lockedbycompanyuser_id)');
        $this->addSql('ALTER TABLE Notification ADD recipientcompanyuser INT DEFAULT NULL');
        $this->addSql('ALTER TABLE Notification ADD CONSTRAINT fk_a765ad32f9eed134 FOREIGN KEY (recipientcompanyuser) REFERENCES companyuser (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_a765ad32f9eed134 ON Notification (recipientcompanyuser)');
        $this->addSql('ALTER TABLE PasswordReset ADD companyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE PasswordReset ADD CONSTRAINT fk_ed52acecac7f69ff FOREIGN KEY (companyuser_id) REFERENCES companyuser (id) ON DELETE CASCADE DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_ed52acecac7f69ff ON PasswordReset (companyuser_id)');
        $this->addSql('ALTER TABLE PollRevision ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE PollRevision ADD lasteditedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE PollRevision ADD CONSTRAINT fk_439c020fd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE PollRevision ADD CONSTRAINT fk_439c020102dd120 FOREIGN KEY (lasteditedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_439c020fd16cee4 ON PollRevision (authorcompanyuser_id)');
        $this->addSql('CREATE INDEX idx_439c020102dd120 ON PollRevision (lasteditedbycompanyuser_id)');
        $this->addSql('ALTER TABLE PollRevisionComment ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE PollRevisionComment ADD CONSTRAINT fk_a6cf0178fd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_a6cf0178fd16cee4 ON PollRevisionComment (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE VacancyRevision ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE VacancyRevision ADD lasteditedbycompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE VacancyRevision ADD CONSTRAINT fk_ffe914bf102dd120 FOREIGN KEY (lasteditedbycompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE VacancyRevision ADD CONSTRAINT fk_ffe914bffd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_ffe914bf102dd120 ON VacancyRevision (lasteditedbycompanyuser_id)');
        $this->addSql('CREATE INDEX idx_ffe914bffd16cee4 ON VacancyRevision (authorcompanyuser_id)');
        $this->addSql('ALTER TABLE VacancyRevisionComment ADD authorcompanyuser_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE VacancyRevisionComment ADD CONSTRAINT fk_ee72b76bfd16cee4 FOREIGN KEY (authorcompanyuser_id) REFERENCES companyuser (id) ON DELETE SET NULL DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_ee72b76bfd16cee4 ON VacancyRevisionComment (authorcompanyuser_id)');
    }
}
