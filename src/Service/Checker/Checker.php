<?php

declare(strict_types=1);

namespace App\Service\Checker;

use App\Entity\Application\AssociationYear;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\Enums\OrganTypes;
use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\SubDecision as SubDecisionModel;
use App\Service\Checker\Annulment as AnnulmentService;
use App\Service\Checker\Document as DocumentService;
use App\Service\Checker\Installation as InstallationService;
use App\Service\Checker\Key as KeyService;
use App\Service\Checker\Meeting as MeetingService;
use App\Service\Checker\Organ as OrganService;
use App\ViewModel\Checker\Error as ErrorModel;
use DateInterval;
use DateTimeImmutable;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

use function array_merge;
use function count;
use function in_array;

class Checker
{
    public function __construct(
        private readonly AnnulmentService $annulmentService,
        private readonly DocumentService $documentService,
        private readonly InstallationService $installationService,
        private readonly KeyService $keyService,
        private readonly MeetingService $meetingService,
        private readonly OrganService $organService,
        private readonly MailerInterface $mailer,
        private readonly string $mailToCheckerResultAddress,
        private readonly string $mailToCheckerResultName,
    ) {
    }

    /**
     * Run every check after each meeting, verifying that no database violation occurs.
     */
    public function check(): void
    {
        $meetings = $this->meetingService->getAllMeetings();

        $reports = [];
        foreach ($meetings as $meeting) {
            $errors = array_merge(
                $this->checkMembersHaveRolesButInactiveOrNotInOrgan($meeting),
                $this->checkMembersInNonExistingOrgans($meeting),
                $this->checkMembersExpiredButStillInOrgan($meeting),
                $this->checkOrganFoundationMeetingType($meeting),
                $this->checkKeyGrantingDuration($meeting),
                $this->checkKeyWithdrawalTime($meeting),
                $this->checkOrganComposition($meeting),
                $this->checkAnnulments($meeting),
                $this->checkDocumentDates($meeting),
            );

            $reports[] = [
                'meeting' => $meeting,
                'errors' => $errors,
            ];
        }

        $this->sendMail($reports);
    }

    /**
     * Check the last meeting (and all previous meetings) for members who are still installed in an organ that was
     * abrogated, meaning they were never discharged.
     */
    public function checkDischarges(): void
    {
        $meeting = $this->meetingService->getLastMeeting();

        $this->sendMail([
            [
                'meeting' => $meeting,
                'errors' => $this->checkMembersInNonExistingOrgans($meeting),
            ],
        ]);
    }

    /**
     * Send an email with the detected errors to the secretary.
     *
     * @param list<array{meeting: MeetingModel, errors: ErrorModel<SubDecisionModel>[]}> $reports
     */
    private function sendMail(array $reports): void
    {
        $message = new TemplatedEmail()
            ->to(new Address($this->mailToCheckerResultAddress, $this->mailToCheckerResultName))
            ->subject('Database Checker Report')
            ->textTemplate('register/checker/report.txt.twig')
            ->context(['reports' => $reports]);

        $this->mailer->send($message);
    }

    /**
     * Check whether there are members in organs that no longer exist: the organ may have been disbanded while
     * members were still installed in it, or the decision that founded it may have been annulled.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkMembersInNonExistingOrgans(MeetingModel $meeting): array
    {
        $errors = [];
        $organs = $this->organService->getAllOrgans($meeting);
        $installations = $this->installationService->getAllInstallations($meeting);

        foreach ($installations as $installation) {
            $installationToOrganFoundation = $installation->foundation->getHash();

            if (
                in_array(
                    $installationToOrganFoundation,
                    $organs,
                    true,
                )
            ) {
                continue;
            }

            $errors[] = new ErrorModel\MemberInNonExistingOrgan(
                $meeting,
                $installation,
            );
        }

        return $errors;
    }

    /**
     * Check whether there are members that have expired but are still in an organ.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkMembersExpiredButStillInOrgan(MeetingModel $meeting): array
    {
        $errors = [];
        $installations = $this->installationService->getAllInstallations($meeting);

        foreach ($installations as $installation) {
            $member = $installation->getMember();

            if (
                $member->getExpiration() >= $meeting->date
                || $member->deleted
            ) {
                continue;
            }

            $errors[] = new ErrorModel\MemberExpiredButStillInOrgan(
                $meeting,
                $installation,
            );
        }

        return $errors;
    }

    /**
     * Check whether members still have a role in an organ without being a member of it, or whether inactive
     * members still have roles.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkMembersHaveRolesButInactiveOrNotInOrgan(MeetingModel $meeting): array
    {
        $errors = [];
        $organs = $this->installationService->getCurrentRolesPerOrgan($meeting);

        // Match on the enum's value: the roles are keyed by it, not by the Dutch string.
        $active = InstallationFunctions::Member->value;
        $inactive = InstallationFunctions::InactiveMember->value;

        foreach ($organs as $organMembers) {
            foreach ($organMembers as $memberRoles) {
                if (
                    isset($memberRoles[$active])
                    && isset($memberRoles[$inactive])
                ) {
                    if (count($memberRoles) > 2) {
                        $errors[] = new ErrorModel\MemberActiveWithRoleAndInactiveInOrgan(
                            $meeting,
                            $memberRoles[$inactive],
                        );
                    } else {
                        $errors[] = new ErrorModel\MemberActiveAndInactiveInOrgan(
                            $meeting,
                            $memberRoles[$active],
                        );
                    }
                } elseif (
                    !isset($memberRoles[$active])
                    && isset($memberRoles[$inactive])
                    && count($memberRoles) > 1
                ) {
                    foreach ($memberRoles as $role => $installation) {
                        if ($inactive === $role) {
                            continue;
                        }

                        $errors[] = new ErrorModel\MemberInactiveInOrganButHasOtherRole(
                            $meeting,
                            $installation,
                            $role,
                        );
                    }
                } elseif (
                    !isset($memberRoles[$active])
                    && !isset($memberRoles[$inactive])
                ) {
                    foreach ($memberRoles as $role => $installation) {
                        $errors[] = new ErrorModel\MemberHasRoleButNotInOrgan(
                            $meeting,
                            $installation,
                            $role,
                        );
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Check that organs are founded at the correct meeting type; for example, ALV committees may only be founded
     * at an ALV.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkOrganFoundationMeetingType(MeetingModel $meeting): array
    {
        $errors = [];
        $organs = $this->organService->getOrgansCreatedAtMeeting($meeting);

        foreach ($organs as $organ) {
            $organType = $organ->organType;
            $meetingType = $organ->decision->meeting->type;

            // Chair's Meetings (VV) cannot be used to found an organ. During General Members Meetings (ALV) only
            // specific organs can be founded: AVC, AVW, KCC, Fraternity, RvA and SC, and these can only be founded
            // at an ALV, not at any other meeting (except virtual meetings).
            //
            // This only applies after October 7, 2021, when the Internal Regulations of the association were updated
            // with respect to fraternities: before that date they could also be founded during a board meeting (BV).
            if (
                MeetingTypes::VV === $meetingType
                || (
                    MeetingTypes::ALV === $meetingType
                    && (
                        OrganTypes::AVC !== $organType
                        && OrganTypes::AVW !== $organType
                        && OrganTypes::Fraternity !== $organType
                        && OrganTypes::KCC !== $organType
                        && OrganTypes::RvA !== $organType
                        && OrganTypes::SC !== $organType
                    )
                )
            ) {
                $errors[] = new ErrorModel\OrganMeetingType($organ);
                continue;
            }

            // Skip fraternities founded during a BV before October 7, 2021; before that date they could be founded
            // there.
            if (
                MeetingTypes::ALV === $meetingType
                || MeetingTypes::VIRT === $meetingType
                || (
                    OrganTypes::AVC !== $organType
                    && OrganTypes::AVW !== $organType
                    && OrganTypes::Fraternity !== $organType
                    && OrganTypes::KCC !== $organType
                    && OrganTypes::RvA !== $organType
                    && OrganTypes::SC !== $organType
                )
            ) {
                continue;
            }

            if (
                OrganTypes::Fraternity === $organType
                && MeetingTypes::BV === $meetingType
                && $organ->decision->meeting->date <= new DateTimeImmutable('2021-10-06')
            ) {
                continue;
            }

            $errors[] = new ErrorModel\OrganMeetingType($organ);
        }

        return $errors;
    }

    /**
     * Checks that key codes that have been granted do not expire too late. In accordance with the Key Policy this
     * means that a key code may not be granted for a period that ends after September 1st of the next association
     * year, and that a key code granted between January 1st, 2020 and July 1st, 2025 may not run for longer than a
     * year.
     *
     * @return ErrorModel[]
     */
    public function checkKeyGrantingDuration(MeetingModel $meeting): array
    {
        $errors = [];
        $grantings = $this->keyService->getKeysGrantedDuringMeeting($meeting);
        // The one-year restriction applies only to key codes granted from 2020-01-01 onwards; BV 1749.15.1 removed
        // the maximum.
        $maxOneYearStart = new DateTimeImmutable('2020-01-01 midnight');
        $maxOneYearCutOff = new DateTimeImmutable('2025-07-01 midnight');

        // `$today` is when the meeting took place
        $today = $meeting->date;
        $todayNextYear = $today->add(new DateInterval('P1Y'));

        $septemberFirstNextAssociationYear = AssociationYear::fromDate($today)->septemberFirst();

        foreach ($grantings as $granting) {
            $until = $granting->until;

            if ($until < $today) {
                $errors[] = new ErrorModel\KeyGrantedInThePast($granting);
            } else {
                if (
                    $today >= $maxOneYearStart
                    && $today < $maxOneYearCutOff
                    && $until > $todayNextYear
                ) {
                    $errors[] = new ErrorModel\KeyGrantedLongerThanOneYear($granting);
                }

                if ($until > $septemberFirstNextAssociationYear) {
                    $errors[] = new ErrorModel\KeyGrantedPastBoundary($granting);
                }
            }
        }

        return $errors;
    }

    /**
     * Checks that no budget, financial statement or body regulation the meeting approved is dated after it. A meeting
     * can only decide on the version in front of it, so a later date describes a document that did not exist yet.
     *
     * @return list<ErrorModel<SubDecisionModel>>
     */
    public function checkDocumentDates(MeetingModel $meeting): array
    {
        $errors = [];
        $documents = array_merge(
            $this->documentService->getBudgetsDuringMeeting($meeting),
            $this->documentService->getOrganRegulationsDuringMeeting($meeting),
        );

        foreach ($documents as $document) {
            if ($document->date <= $meeting->date) {
                continue;
            }

            $errors[] = new ErrorModel\DocumentDatedAfterMeeting($document);
        }

        return $errors;
    }

    /**
     * @return ErrorModel[]
     */
    public function checkKeyWithdrawalTime(MeetingModel $meeting): array
    {
        $errors = [];
        $withdrawals = $this->keyService->getKeysWithdrawnDuringMeeting($meeting);

        foreach ($withdrawals as $withdrawal) {
            if ($withdrawal->withdrawnOn <= $withdrawal->granting->until) {
                continue;
            }

            $errors[] = new ErrorModel\KeyWithdrawnPastOriginalGranting($withdrawal);
        }

        return $errors;
    }

    /**
     * Checks that the organs that exist are made up the way the Articles of Association and the Internal Regulations
     * require, i.e. that they have a chair, enough members, and no inactive members where the type does not have those.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkOrganComposition(MeetingModel $meeting): array
    {
        $errors = [];
        $organs = $this->organService->getAllOrganFoundations($meeting);
        $installations = [];

        foreach ($this->installationService->getAllInstallations($meeting) as $installation) {
            $installations[$installation->foundation->getHash()][] = $installation;
        }

        foreach ($organs as $hash => $organ) {
            $type = $organ->organType;
            $members = [];
            $chairs = [];

            foreach ($installations[$hash] ?? [] as $installation) {
                $function = $installation->function;
                $lidnr = $installation->getMember()->lidnr;

                if (InstallationFunctions::Member === $function) {
                    $members[$lidnr] = $lidnr;
                }

                if (InstallationFunctions::Chair === $function) {
                    $chairs[$lidnr] = $lidnr;
                }

                if (
                    InstallationFunctions::InactiveMember !== $function
                    || $type->allowsInactiveMembers()
                ) {
                    continue;
                }

                $errors[] = new ErrorModel\MemberInactiveInOrganWithoutInactiveMembers(
                    $meeting,
                    $installation,
                );
            }

            if (count($members) < $type->getMinimumMembers()) {
                $errors[] = new ErrorModel\OrganTooSmall(
                    $meeting,
                    $organ,
                    count($members),
                );
            } elseif (
                $type->requiresChair()
                && [] === $chairs
            ) {
                // An organ that is too small is already reported as such, so a missing chair is only reported when
                // the organ has enough members.
                $errors[] = new ErrorModel\OrganWithoutChair(
                    $meeting,
                    $organ,
                );
            }
        }

        return $errors;
    }

    /**
     * Checks that the annulments made during a meeting could have been made at all.
     *
     * These are rejected when a decision is entered, so anything found here predates that or was entered by hand.
     *
     * @param MeetingModel $meeting The meeting after which the register state is checked.
     *
     * @return ErrorModel[]
     */
    public function checkAnnulments(MeetingModel $meeting): array
    {
        $errors = [];

        foreach ($this->annulmentService->getAnnulmentsAtMeeting($meeting) as $annulment) {
            if ($this->annulmentService->annulsAnAnnulment($annulment)) {
                $errors[] = new ErrorModel\AnnulmentOfAnnulment(
                    $meeting,
                    $annulment,
                );
            }

            if ($this->annulmentService->annulsALaterDecision($annulment)) {
                $errors[] = new ErrorModel\AnnulmentOfLaterDecision(
                    $meeting,
                    $annulment,
                );
            }

            if ([] === $this->annulmentService->getEarlierAnnulments($annulment)) {
                continue;
            }

            $errors[] = new ErrorModel\DecisionAnnulledMoreThanOnce(
                $meeting,
                $annulment,
            );
        }

        return $errors;
    }
}
