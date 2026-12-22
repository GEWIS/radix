<?php

declare(strict_types=1);

namespace App\Service\Register;

use App\Entity\Register\Address as AddressModel;
use App\Entity\Register\AuditEntry as AuditEntryModel;
use App\Entity\Register\AuditMailingListMembership;
use App\Entity\Register\AuditNote as AuditNoteModel;
use App\Entity\Register\AuditRenewal as AuditRenewalModel;
use App\Entity\Register\Enums\AddressTypes;
use App\Entity\Register\Enums\AttentionReasons;
use App\Entity\Register\Enums\MailingListMemberAction;
use App\Entity\Register\Enums\MailingListMemberOrigin;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Enums\PostalRegions;
use App\Entity\Register\Enums\ProspectiveMemberFilter;
use App\Entity\Register\Enums\Studies;
use App\Entity\Register\MailingListMember as MailingListMemberModel;
use App\Entity\Register\Member as MemberModel;
use App\Entity\Register\Membership as MembershipModel;
use App\Entity\Register\PaymentLink;
use App\Entity\Register\ProspectiveMember as ProspectiveMemberModel;
use App\Entity\Register\RenewalLink as RenewalLinkModel;
use App\Entity\User\User;
use App\Form\Register\Registration\RegistrationData;
use App\Message\Register\RefundProblemEmail;
use App\Message\Register\RegistrationUpdate;
use App\Message\Register\RegistrationUpdateEmail;
use App\Repository\Register\ActionLinkRepository;
use App\Repository\Register\AuditEntryRepository;
use App\Repository\Register\MailingListMemberRepository;
use App\Repository\Register\MailingListRepository;
use App\Repository\Register\MemberRepository;
use App\Repository\Register\ProspectiveMemberRepository;
use App\Service\Checker\Renewal as RenewalService;
use App\Validator\Register\BulkMemberIds;
use DateTimeImmutable;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_diff;
use function array_merge;
use function array_unique;
use function array_values;
use function assert;
use function date;
use function in_array;
use function uasort;

class Member
{
    /** How far ahead an expiring membership is worth acting on. */
    public const int EXPIRES_WITHIN_DAYS = 30;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly MailingListRepository $mailingListRepository,
        private readonly MailingListMemberRepository $mailingListMemberRepository,
        private readonly ActionLinkRepository $actionLinkRepository,
        private readonly AuditEntryRepository $auditEntryRepository,
        private readonly MemberRepository $memberRepository,
        private readonly ProspectiveMemberRepository $prospectiveMemberRepository,
        private readonly MailingListService $mailingListService,
        private readonly RenewalService $renewalService,
        private readonly Security $security,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * Subscribe a member from the collected sign-up data.
     *
     * Returns null when the address is already in use. The sign-up form rejects a duplicate on the step that
     * collects it, so an address in use here was taken while the rest of the form was being filled in.
     */
    public function subscribe(RegistrationData $data): ?ProspectiveMemberModel
    {
        if (
            null === $data->email
            || $this->memberRepository->hasMemberWith($data->email)
            || $this->prospectiveMemberRepository->hasMemberWith($data->email)
        ) {
            return null;
        }

        $prospectiveMember = new ProspectiveMemberModel();
        $prospectiveMember->email = $data->email;
        $prospectiveMember->initials = (string) $data->initials;
        $prospectiveMember->firstName = (string) $data->firstName;
        $prospectiveMember->middleName = $data->middleName;
        $prospectiveMember->lastName = (string) $data->lastName;
        $prospectiveMember->studentNumber = $data->studentNumber;
        $prospectiveMember->birth = $data->birth ?? new DateTimeImmutable();
        $prospectiveMember->study = $data->study ?? Studies::Other;

        $date = new DateTimeImmutable('today');
        $prospectiveMember->changedOn = $date;

        $address = new AddressModel();
        $address->type = AddressTypes::Student;
        $address->country = $data->country ?? PostalRegions::Netherlands;
        $address->street = (string) $data->street;
        $address->number = (string) $data->number;
        $address->postalCode = (string) $data->postalCode;
        $address->city = (string) $data->city;
        $address->phone = $data->phone;
        $prospectiveMember->setAddress($address);

        $prospectiveMember->addLists($data->lists);

        foreach ($this->mailingListRepository->findDefault() as $list) {
            $prospectiveMember->addList($list->name);
        }

        $this->prospectiveMemberRepository->persist($prospectiveMember);

        // Create a payment link for the prospective member in the event that the checkout did not succeed.
        $paymentLink = new PaymentLink();
        $paymentLink->prospectiveMember = $prospectiveMember;
        $prospectiveMember->setPaymentLink($paymentLink);
        $this->actionLinkRepository->persist($paymentLink);

        return $prospectiveMember;
    }

    /**
     * Queue an email to the (prospective) member and the secretary with an update on the (prospective) member's
     * registration.
     *
     * Only the membership number is passed; the record is read back and rendered by
     * {@see \App\MessageHandler\Register\RegistrationUpdateEmailHandler}. Every caller has flushed by the time it
     * gets here, so the record can be read back.
     */
    public function sendRegistrationUpdateEmail(
        MemberModel|ProspectiveMemberModel $member,
        RegistrationUpdate $type,
    ): void {
        $this->bus->dispatch(
            new RegistrationUpdateEmail(
                $type,
                $member->lidnr,
            ),
        );
    }

    public function sendRefundProblemEmail(
        string $refundId,
        string $refundStatus,
    ): void {
        $this->bus->dispatch(
            new RefundProblemEmail(
                $refundId,
                $refundStatus,
            ),
        );
    }

    /**
     * Turn a prospective member into a member.
     *
     * The member is built from the prospective member, whose data was validated when they registered; only the
     * membership type is decided during approval. Returns `null` when the checkout does not (yet) allow approval.
     */
    public function finalizeSubscription(
        MembershipTypes $membershipType,
        ProspectiveMemberModel $prospectiveMember,
    ): ?MemberModel {
        if (!$prospectiveMember->canBeApproved()) {
            return null;
        }

        if ($this->memberRepository->hasMemberWith($prospectiveMember->email)) {
            // phpcs:ignore -- user-visible strings should not be split
            throw new RuntimeException('You cannot approve this member. A member with this email address already exists. Make sure this is not an error in the database. Disapproving will refund the member, so make sure they paid twice before refunding.');
        }

        $member = new MemberModel();
        $member->initials = $prospectiveMember->initials;
        $member->firstName = $prospectiveMember->firstName;
        $member->middleName = $prospectiveMember->middleName;
        $member->lastName = $prospectiveMember->lastName;
        $member->setEmail($prospectiveMember->email);
        $member->setBirth($prospectiveMember->birth);
        $member->study = $prospectiveMember->study;
        $member->studentNumber = $prospectiveMember->studentNumber;

        $date = new DateTimeImmutable('today');
        $member->changedOn = $date;

        $membership = new MembershipModel(
            member: $member,
            type: $membershipType,
            startDate: null,
            endDate: null,
        );
        $member->addMembership($membership);

        $member->addAddresses($prospectiveMember->getAddresses());

        // The subscriptions chosen on the registration form, keyed by name so that a list that is both offered and
        // subscribed to by default is only added once.
        $lists = [];
        foreach ($this->mailingListRepository->findAllOnForm() as $list) {
            if (
                !in_array(
                    $list->name,
                    $prospectiveMember->getLists(),
                    true,
                )
            ) {
                continue;
            }

            $lists[$list->name] = $list;
        }

        foreach ($this->mailingListRepository->findDefault() as $list) {
            $lists[$list->name] = $list;
        }

        foreach ($lists as $list) {
            // Ignore the Listmonk sync lock here: this information always needs to be persisted, and
            // the subscriptions are cascade-persisted through `$member`.
            $mailingListMember = new MailingListMemberModel();
            $mailingListMember->mailingList = $list;
            $mailingListMember->setMember($member);
            // Force cascade by adding to member.
            $member->addList($mailingListMember);
        }

        $membership->setPaid(20);

        $this->memberRepository->persist($member);

        $this->removeProspective($prospectiveMember);

        $this->sendRegistrationUpdateEmail(
            $member,
            RegistrationUpdate::Welcome,
        );

        return $member;
    }

    /**
     * Get member info.
     */
    public function getMember(int $id): ?MemberModel
    {
        return $this->memberRepository->findSimple($id);
    }

    /**
     * Get prospective member info
     *
     * @return array{
     *     member: ?ProspectiveMemberModel,
     *     canBeApproved: ?bool,
     *     canDelete: ?bool,
     *     canResendPaymentLink: ?bool,
     *     approveMessages: ?array<array-key, string[]>,
     * }
     */
    public function getProspectiveMember(int $id): array
    {
        $member = $this->prospectiveMemberRepository->find($id);

        if (null === $member) {
            return [
                'member' => null,
                'canBeApproved' => null,
                'canDelete' => null,
                'canResendPaymentLink' => null,
                'approveMessages' => null,
            ];
        }

        $approveMessages = [];

        // During the remainder of 2026, show a warning.
        if (2026 >= date('Y')) {
            $approveMessages[] = [
                'info',
                // phpcs:ignore -- user-visible strings should not be split
                '<b>Warning:</b> TU/e data is no longer automatically being checked as of 2026. Suggestions are based on member-inputted information.',
            ];
        }

        if ($member->study->isMcsStudy()) {
            $approveMessages[] = [
                'success',
                // phpcs:ignore -- user-visible strings should not be split
                '<b>Info:</b> Member studies at department. Recommended membership type: <strong>Gewoon lid</strong>.',
            ];
        } elseif ($member->study->isEngDPhD()) {
            $approveMessages[] = [
                'warning',
                // phpcs:ignore -- user-visible strings should not be split
                '<b>Warning:</b> Member is EngD/PhD candidate. Recommended membership type: <strong>Extern lid</strong>.',
            ];
        } else {
            $approveMessages[] = [
                'danger',
                // phpcs:ignore -- user-visible strings should not be split
                '<b>Warning:</b> Member does not study at department, manual check needed.',
            ];
        }

        return [
            'member' => $member,
            'canBeApproved' => $member->canBeApproved(),
            'canDelete' => $member->canBeDeleted(),
            'canResendPaymentLink' => $member->canResendPaymentLink(),
            'approveMessages' => $approveMessages,
        ];
    }

    /**
     * Toggle whether a member receives the supremum.
     */
    public function setSupremum(
        MemberModel $member,
        string $value,
    ): void {
        $member->supremum = $value;

        $this->memberRepository->persist($member);
    }

    /**
     * Search for members that are not deleted, expired, or hidden.
     *
     * @return MemberModel[]
     */
    public function searchFiltered(string $query): array
    {
        return $this->memberRepository->search($query);
    }

    /**
     * How many members each overview filter selects over the whole register, for the tabs above the member list.
     *
     * @return array<string, int>
     */
    public function overviewCounts(): array
    {
        return $this->memberRepository->countsForOverview('');
    }

    /**
     * Check whether a member can be removed.
     */
    public function canRemove(MemberModel $member): bool
    {
        return $this->memberRepository->canRemove($member);
    }

    /**
     * Remove a member.
     */
    public function remove(MemberModel $member): void
    {
        foreach ($member->getMailingListMemberships() as $mailingListMembership) {
            $mailingListMembership->toBeDeleted = true;
            $mailingListMembership->unsetMember();
            $this->mailingListMemberRepository->persist($mailingListMembership);
        }

        if ($this->canRemove($member)) {
            $this->memberRepository->remove($member);
        } else {
            $this->clear($member);
        }
    }

    /**
     * Remove all members that are expired on or before some date.
     */
    public function removeExpiredMembers(DateTimeImmutable $expiration): void
    {
        $members = $this->memberRepository->findExpired($expiration);

        foreach ($members as $member) {
            $this->remove($member);
        }
    }

    /**
     * Remove a prospective member.
     */
    public function removeProspective(ProspectiveMemberModel $member): void
    {
        $paymentLink = $member->getPaymentLink();
        if (null !== $paymentLink) {
            $this->actionLinkRepository->remove($paymentLink);
        }

        $this->prospectiveMemberRepository->remove($member);
    }

    /**
     * Remove all prospective members whose last Checkout Session has fully expired (1 + 30 + 1 day ago) or failed 31
     * days ago or who don't have a checkout session.
     */
    public function removeExpiredProspectiveMembers(): void
    {
        $prospectiveMembers = array_merge(
            $this->prospectiveMemberRepository->findWithFullyExpiredOrFailedCheckout(),
            $this->prospectiveMemberRepository->findWithoutCheckout(),
        );

        foreach ($prospectiveMembers as $prospectiveMember) {
            $this->removeProspective($prospectiveMember);
        }
    }

    /**
     * Clear a member.
     */
    public function clear(MemberModel $member): void
    {
        foreach ($member->getAddresses() as $address) {
            $this->memberRepository->removeAddress($address);
        }

        foreach ($member->getAuditEntries() as $auditEntry) {
            $this->auditEntryRepository->remove($auditEntry);
        }

        $date = new DateTimeImmutable('0001-01-01 00:00:00');

        $member->setEmail(null);
        $member->studentNumber = null;
        $member->study = Studies::Unknown;
        $member->lastCheckedOn = null;
        $member->changedOn = new DateTimeImmutable();
        $member->setBirth($date);
        $member->supremum = 'optout';
        $member->hidden = true;
        $member->deleted = true;
        $member->unsetMemberships();
        $this->unsubscribeLists(
            $member,
            false,
        );

        $this->memberRepository->persist($member);
    }

    /**
     * Edit a member.
     *
     * The form is bound to the member and submitted by the caller.
     */
    public function edit(
        MemberModel $member,
        FormInterface $form,
    ): ?MemberModel {
        if (!$form->isValid()) {
            return null;
        }

        $date = new DateTimeImmutable('today');
        $member->changedOn = $date;

        $this->memberRepository->persist($member);

        return $member;
    }

    /**
     * Edit membership by the secretary.
     */
    public function membership(
        MemberModel $member,
        FormInterface $form,
    ): ?MemberModel {
        // An honorary member cannot move to another membership type: there is no good transition because of the
        // dates and expirations.
        if (MembershipTypes::Honorary === $member->getCurrentOrLastMembership()->type) {
            throw new RuntimeException('Unable to change membership type of honorary member.');
        }

        if (!$form->isValid()) {
            return null;
        }

        $data = $form->getData();
        $member = $this->applyMembershipChange(
            $member,
            $data['type'],
            $data['changeDate'],
        );

        // The secretary has now done what a renewal link would have invited the member to do themselves, so the
        // link must not stay usable.
        foreach ($this->actionLinkRepository->findRenewalByMember($member->lidnr) ?? [] as $renewalLink) {
            $renewalLink->used = true;
            $this->actionLinkRepository->persist($renewalLink);
        }

        return $member;
    }

    /**
     * The bulk renewal of a batch of memberships: what the membership numbers would do, and what confirming them did.
     *
     * Confirming re-runs the check that produced the preview rather than trusting one, so a membership that was
     * renewed in between is refused instead of renewed twice.
     *
     * @return array{
     *     preview: ?array{
     *         membership_type: MembershipTypes,
     *         rows: array<int, array{
     *             member_id: int,
     *             member: ?MemberModel,
     *             current_expiration: ?string,
     *             new_expiration: ?string,
     *             valid: bool,
     *             message: string,
     *             executed: bool,
     *         }>,
     *         valid_count: int,
     *         invalid_count: int,
     *     },
     *     result: ?array{executed_count: int},
     * }
     */
    public function bulkRenewal(
        string $memberIds,
        ?MembershipTypes $membershipType,
        bool $confirm,
    ): array {
        if (null === $membershipType) {
            return [
                'preview' => null,
                'result' => null,
            ];
        }

        $preview = $this->buildBulkRenewalPreview(
            $this->parseMemberIds($memberIds),
            $membershipType,
        );

        if (!$confirm) {
            return [
                'preview' => $preview,
                'result' => null,
            ];
        }

        $executedCount = 0;

        foreach ($preview['rows'] as $index => $row) {
            if (
                !$row['valid']
                || null === $row['member']
            ) {
                continue;
            }

            try {
                $lastMembership = $row['member']->getLastMembership();
                assert($lastMembership instanceof MembershipModel);

                $preview['rows'][$index]['member'] = $this->applyMembershipChange(
                    $row['member'],
                    $membershipType,
                    $lastMembership->endDate,
                );
                $preview['rows'][$index]['executed'] = true;
                $preview['rows'][$index]['message'] = $this->translator->trans('Renewed.');
                $executedCount++;
            } catch (RuntimeException $exception) {
                $preview['rows'][$index]['valid'] = false;
                $preview['rows'][$index]['message'] = $exception->getMessage();
            }
        }

        return [
            'preview' => $preview,
            'result' => ['executed_count' => $executedCount],
        ];
    }

    /**
     * @param int[] $memberIds
     *
     * @return array{
     *     membership_type: MembershipTypes,
     *     rows: array<int, array{
     *         member_id: int,
     *         member: ?MemberModel,
     *         current_expiration: ?string,
     *         new_expiration: ?string,
     *         valid: bool,
     *         message: string,
     *         executed: bool,
     *     }>,
     *     valid_count: int,
     *     invalid_count: int,
     * }
     */
    private function buildBulkRenewalPreview(
        array $memberIds,
        MembershipTypes $membershipType,
    ): array {
        $rows = [];
        $validCount = 0;
        $invalidCount = 0;

        $now = new DateTimeImmutable();

        foreach ($memberIds as $memberId) {
            $member = $this->getMember($memberId);

            if (null === $member) {
                $rows[] = $this->bulkRenewalRow(
                    $memberId,
                    null,
                    null,
                    null,
                    false,
                    $this->translator->trans('Member not found.'),
                );
                $invalidCount++;

                continue;
            }

            if ($member->deleted) {
                $rows[] = $this->bulkRenewalRow(
                    $memberId,
                    $member,
                    $member->getExpiration()->format('Y-m-d'),
                    null,
                    false,
                    $this->translator->trans('Member is deleted.'),
                );
                $invalidCount++;

                continue;
            }

            // resolveMembershipChange allows renewing memberships that have not started yet; bulk renewal does not.
            if ($member->getLastMembership()->getStartDate() > $now) {
                $rows[] = $this->bulkRenewalRow(
                    $memberId,
                    $member,
                    $member->getExpiration()->format('Y-m-d'),
                    null,
                    false,
                    $this->translator->trans('Member already has a future membership.'),
                );
                $invalidCount++;

                continue;
            }

            try {
                $lastMembership = $member->getLastMembership();
                assert($lastMembership instanceof MembershipModel);
                $resolvedChange = $this->resolveMembershipChange(
                    $member,
                    $membershipType,
                    $lastMembership->endDate,
                );

                $rows[] = $this->bulkRenewalRow(
                    $memberId,
                    $member,
                    $resolvedChange['oldExpiration']->format('Y-m-d'),
                    $resolvedChange['newExpiration']->format('Y-m-d'),
                    true,
                    $this->translator->trans('Ready to renew.'),
                );
                $validCount++;
            } catch (RuntimeException $exception) {
                $rows[] = $this->bulkRenewalRow(
                    $memberId,
                    $member,
                    $member->getExpiration()->format('Y-m-d'),
                    null,
                    false,
                    $exception->getMessage(),
                );
                $invalidCount++;
            }
        }

        return [
            'membership_type' => $membershipType,
            'rows' => $rows,
            'valid_count' => $validCount,
            'invalid_count' => $invalidCount,
        ];
    }

    /**
     * One row of the bulk renewal preview. Every row starts with executed set to false; the confirm pass updates
     * the renewed rows in place.
     *
     * @return array{
     *     member_id: int,
     *     member: ?MemberModel,
     *     current_expiration: ?string,
     *     new_expiration: ?string,
     *     valid: bool,
     *     message: string,
     *     executed: bool,
     * }
     */
    private function bulkRenewalRow(
        int $memberId,
        ?MemberModel $member,
        ?string $currentExpiration,
        ?string $newExpiration,
        bool $valid,
        string $message,
    ): array {
        return [
            'member_id' => $memberId,
            'member' => $member,
            'current_expiration' => $currentExpiration,
            'new_expiration' => $newExpiration,
            'valid' => $valid,
            'message' => $message,
            'executed' => false,
        ];
    }

    /**
     * The date the membership would run until after being extended once more.
     *
     * The period is built the same way {@see self::expiration()} builds the one it stores, so what is shown in the
     * confirmation cannot differ from what is executed.
     */
    public function getExtendedExpiration(MemberModel $member): DateTimeImmutable
    {
        $membership = $member->getCurrentOrLastMembership();

        return new MembershipModel(
            member: $member,
            type: $membership->type,
            startDate: $membership->endDate,
        )->endDate;
    }

    /**
     * Extend the duration of the membership.
     */
    public function expiration(MemberModel $member): ?MemberModel
    {
        $newMembership = new MembershipModel(
            member: $member,
            type: $member->getCurrentOrLastMembership()->type,
            startDate: $member->getCurrentOrLastMembership()->endDate,
            endDate: null,
        );
        $member->addMembership($newMembership);

        $this->memberRepository->persist($member);

        return $member;
    }

    /**
     * Persist the address in a submitted form. The form is bound to the address returned by
     * {@see self::getAddress()} and submitted by the caller.
     */
    public function saveAddress(FormInterface $form): ?AddressModel
    {
        if (!$form->isValid()) {
            return null;
        }

        $address = $form->getData();
        assert($address instanceof AddressModel);

        $this->memberRepository->persistAddress($address);

        return $address;
    }

    /**
     * Remove address.
     */
    public function removeAddress(
        MemberModel $member,
        AddressTypes $type,
    ): ?MemberModel {
        $address = $this->memberRepository->findMemberAddress(
            $member,
            $type,
        );
        $this->memberRepository->removeAddress($address);

        return $member;
    }

    /**
     * Whether a Listmonk sync is running.
     *
     * While it is, the pending states on the subscriptions are being turned into real ones, and an edit made in
     * between would be lost, so the subscriptions of a member cannot be offered for editing.
     */
    public function isMailingListSyncLocked(): bool
    {
        return $this->mailingListService->isSyncLocked();
    }

    /**
     * Update a member's mailing list subscriptions.
     */
    public function subscribeLists(
        MemberModel $member,
        FormInterface $form,
    ): ?MemberModel {
        if ($this->mailingListService->isSyncLocked()) {
            return null;
        }

        $data = $form->getData();

        /** @var string[] $selectedLists */
        $selectedLists = $data['lists'] ?: [];
        $currentLists = $member->getMailingListMemberships()->map(
            static function (MailingListMemberModel $subscription) {
                return $subscription->mailingList->name;
            },
        )->toArray();

        $toRemove = array_diff(
            $currentLists,
            $selectedLists,
        );
        $toAdd = array_diff(
            $selectedLists,
            $currentLists,
        );

        // When a member unsubscribes, the entry is marked for deletion; a sync removes it later.
        foreach ($toRemove as $list) {
            $list = $this->mailingListRepository->find($list);

            if (null === $list) {
                continue;
            }

            $membership = $this->mailingListMemberRepository->findByListAndMember(
                $list,
                $member,
            );
            $membership->toBeDeleted = true;

            $this->auditEntryRepository->persist(
                AuditMailingListMembership::create(
                    MailingListMemberAction::Remove,
                    MailingListMemberOrigin::Manual,
                    $member,
                    $list,
                    $membership->email,
                    $this->auditUser(),
                ),
            );
        }

        foreach ($toAdd as $list) {
            $list = $this->mailingListRepository->find($list);

            if (null === $list) {
                continue;
            }

            $mailingListMember = new MailingListMemberModel();
            $mailingListMember->mailingList = $list;
            $mailingListMember->setMember($member);
            // Force cascade by adding to member.
            $member->addList($mailingListMember);

            $this->auditEntryRepository->persist(
                AuditMailingListMembership::create(
                    MailingListMemberAction::Add,
                    MailingListMemberOrigin::Manual,
                    $member,
                    $list,
                    $mailingListMember->email,
                    $this->auditUser(),
                ),
            );
        }

        // Cascade-persist through the member.
        $this->memberRepository->persist($member);

        return $member;
    }

    /**
     * Unsubscribe a member from all mailing lists. This is used when removing or clearing a member.
     *
     * Clearing removes the audit entries along with the member, so it passes `false`; the parameter defaults to
     * `true` so that a caller cannot forget to audit.
     */
    public function unsubscribeLists(
        MemberModel $member,
        bool $recordAudit = true,
    ): void {
        foreach ($member->getMailingListMemberships() as $mailingListMembership) {
            $mailingListMembership->toBeDeleted = true;

            if ($recordAudit) {
                $this->auditEntryRepository->persist(
                    AuditMailingListMembership::create(
                        MailingListMemberAction::Remove,
                        MailingListMemberOrigin::Manual,
                        $member,
                        $mailingListMembership->mailingList,
                        $mailingListMembership->email,
                        $this->auditUser(),
                    ),
                );
            }

            $this->mailingListMemberRepository->persist($mailingListMembership);
        }
    }

    /**
     * Add audit note to a member.
     */
    public function addAuditNote(
        MemberModel $member,
        FormInterface $form,
    ): ?AuditNoteModel {
        if (!$form->isValid()) {
            return null;
        }

        $auditNote = $form->getData();
        assert($auditNote instanceof AuditNoteModel);
        $auditNote->user = $this->auditUser();

        $this->addAuditEntry(
            $member,
            $auditNote,
        );

        return $auditNote;
    }

    private function addAuditEntry(
        MemberModel $member,
        AuditEntryModel $auditEntry,
    ): AuditEntryModel {
        $auditEntry->setMember($member);
        $this->auditEntryRepository->persist($auditEntry);

        return $auditEntry;
    }

    /**
     * @return array{
     *     members: int,
     *     graduates: int,
     *     expired: int,
     *     prospectives: array{
     *       total: int,
     *       paid: int,
     *     },
     * }
     */
    public function getStatusFigures(): array
    {
        $totalInclExpired = $this->memberRepository->countMembers(
            includeGraduates: true,
            includeExpired: true,
        );
        $totalExclExpired = $this->memberRepository->countMembers(
            includeGraduates: true,
        );
        $nongraduatesExclExpired = $this->memberRepository->countMembers();

        return [
            'members' => $nongraduatesExclExpired,
            'graduates' => $totalExclExpired - $nongraduatesExclExpired,
            'expired' => $totalInclExpired - $totalExclExpired,
            'prospectives' => [
                'total' => $this->prospectiveMemberRepository->count([]),
                'paid' => $this->getPaidProspectivesCount(),
            ],
        ];
    }

    /**
     * How many members have a current membership of each type.
     *
     * Kept out of the status figures because only the dashboard uses it.
     *
     * @return array<string, int>
     */
    public function getMembershipBreakdown(): array
    {
        return $this->memberRepository->countByMembershipType();
    }

    /**
     * Prospective members who have paid. Counted on its own so the sidebar badge does not have to load the whole
     * state of the register.
     */
    public function getPaidProspectivesCount(): int
    {
        return $this->prospectiveMemberRepository->countForFilter(ProspectiveMemberFilter::Paid);
    }

    /**
     * Split the raw bulk renewal input into membership numbers.
     *
     * The input is expected to have passed the bulk membership number constraint already; anything that survives here
     * is cast rather than rejected.
     *
     * @return int[]
     */
    private function parseMemberIds(string $rawMemberIds): array
    {
        $memberIds = [];

        foreach (BulkMemberIds::tokenize($rawMemberIds) as $token) {
            $memberIds[] = (int) $token;
        }

        return $memberIds;
    }

    /**
     * @return array{
     *     currentType: MembershipTypes,
     *     oldExpiration: DateTimeImmutable,
     *     newExpiration: DateTimeImmutable,
     *     changeDate: DateTimeImmutable,
     *     lastMembership: MembershipModel,
     * }
     */
    private function resolveMembershipChange(
        MemberModel $member,
        MembershipTypes $newType,
        ?DateTimeImmutable $changeDate = null,
    ): array {
        $currentMembership = $member->getCurrentOrLastMembership();

        if (null === $currentMembership) {
            throw new RuntimeException('Unable to change membership type without a membership.');
        }

        if (MembershipTypes::Honorary === $currentMembership->type) {
            throw new RuntimeException('Unable to change membership type of honorary member.');
        }

        $lastMembership = $member->getLastMembership();
        assert($lastMembership instanceof MembershipModel);

        $effectiveChangeDate = ($changeDate ?? new DateTimeImmutable())->setTime(
            0,
            0,
        );

        if ($effectiveChangeDate < $lastMembership->getStartDate()) {
            $effectiveChangeDate = $lastMembership->getStartDate();
        }

        if ($effectiveChangeDate > $lastMembership->endDate) {
            $effectiveChangeDate = $lastMembership->endDate;
        }

        $newExpiration = $effectiveChangeDate->getTimestamp() === $lastMembership->getStartDate()->getTimestamp()
            ? $lastMembership->endDate
            : new MembershipModel(
                $member,
                $newType,
                $effectiveChangeDate,
            )->endDate;

        return [
            'currentType' => $lastMembership->type,
            'oldExpiration' => $member->getExpiration(),
            'newExpiration' => $newExpiration,
            'changeDate' => $effectiveChangeDate,
            'lastMembership' => $lastMembership,
        ];
    }

    private function applyMembershipChange(
        MemberModel $member,
        MembershipTypes $newType,
        ?DateTimeImmutable $changeDate = null,
    ): MemberModel {
        $resolvedChange = $this->resolveMembershipChange(
            $member,
            $newType,
            $changeDate,
        );

        $date = new DateTimeImmutable('today');
        $member->changedOn = $date;

        $renewalAudit = new AuditRenewalModel();
        $renewalAudit->oldExpiration = $resolvedChange['oldExpiration'];

        $lastMembership = $resolvedChange['lastMembership'];
        $effectiveChangeDate = $resolvedChange['changeDate'];

        if ($effectiveChangeDate->getTimestamp() === $lastMembership->getStartDate()->getTimestamp()) {
            $lastMembership->type = $newType;
        } else {
            $lastMembership->setEndDate($effectiveChangeDate);
            $member->addMembership(new MembershipModel(
                member: $member,
                type: $newType,
                startDate: $effectiveChangeDate,
                endDate: null,
            ));
        }

        $renewalAudit->newExpiration = $resolvedChange['newExpiration'];
        $renewalAudit->user = $this->auditUser();
        $this->addAuditEntry(
            $member,
            $renewalAudit,
        );
        $this->memberRepository->persist($member);

        return $member;
    }

    /**
     * Get the address to bind an address form to.
     *
     * When creating, a new address of the requested type is attached to the member; otherwise the member's existing
     * address of that type is returned.
     */
    public function getAddress(
        MemberModel $member,
        AddressTypes $type,
        bool $create = false,
    ): ?AddressModel {
        if ($create) {
            $address = new AddressModel();
            $address->setMember($member);
            $address->type = $type;

            return $address;
        }

        return $this->memberRepository->findMemberAddress(
            $member,
            $type,
        );
    }

    /**
     * Get the members requiring attention
     *
     * @return array{
     *     days: int,
     *     rows: array<int, array{
     *         member: MemberModel,
     *         reasons: AttentionReasons[],
     *     }>,
     *     bulk_renewal_shortcuts: array{
     *         expiring_active: int[],
     *         expiring_non_active: int[],
     *     },
     * }
     */
    public function getMembersRequiringAttention(int $days = self::EXPIRES_WITHIN_DAYS): array
    {
        $members = [];
        $reasons = [];
        $bulkRenewalShortcuts = [
            'expiring_active' => [],
            'expiring_non_active' => [],
        ];

        /** @var array<value-of<AttentionReasons>, MemberModel[]> $combined */
        $combined = [];

        $combined[AttentionReasons::MissingEmail->value] = $this->memberRepository->findAttentionWithoutEmail();
        $combined[AttentionReasons::MissingStudentNumberOrdinary->value] =
        $this->memberRepository->findAttentionWithoutStudentNumber();
        $combined[AttentionReasons::ExpiringExternalNonActive->value] =
        $this->memberRepository->findAttentionExpiring(
            includeActive: false,
            includeNonActive: true,
            specificType: MembershipTypes::External,
            expiresWithinDays: $days,
        );
        $combined[AttentionReasons::ExpiringExternalActive->value] = $this->memberRepository->findAttentionExpiring(
            includeActive: true,
            includeNonActive: false,
            specificType: MembershipTypes::External,
            expiresWithinDays: $days,
        );
        $combined[AttentionReasons::ExpiringOrdinaryActive->value] = $this->memberRepository->findAttentionExpiring(
            includeActive: true,
            includeNonActive: false,
            specificType: MembershipTypes::Ordinary,
            expiresWithinDays: $days,
        );
        $combined[AttentionReasons::ExpiringOrdinaryNonActive->value] = $this->memberRepository->findAttentionExpiring(
            includeActive: false,
            includeNonActive: true,
            specificType: MembershipTypes::Ordinary,
            expiresWithinDays: $days,
        );
        $combined[AttentionReasons::ExpiringGraduateActiveInactive->value] =
        $this->memberRepository->findAttentionExpiring(
            includeActive: true,
            includeNonActive: false,
            inActiveIsActive: true,
            specificType: MembershipTypes::Graduate,
            expiresWithinDays: $days,
        );

        foreach (AttentionReasons::cases() as $reason) {
            if ($reason->includeBulkActiveMemberRenewal()) {
                foreach ($combined[$reason->value] ?? [] as $member) {
                    $bulkRenewalShortcuts['expiring_active'][] = $member->lidnr;
                }
            }

            if ($reason->includeBulkGraduateConversion()) {
                foreach ($combined[$reason->value] ?? [] as $member) {
                    $bulkRenewalShortcuts['expiring_non_active'][] = $member->lidnr;
                }
            }

            // A member can appear under several reasons, which are collected into the single row for that member.
            foreach ($combined[$reason->value] ?? [] as $member) {
                $members[$member->lidnr] = $member;
                $reasons[$member->lidnr][] = $reason;
            }
        }

        uasort(
            $members,
            static function (MemberModel $a, MemberModel $b) {
                return ($a->getExpiration() <=> $b->getExpiration()) * 10
                    + ($a->lastName <=> $b->lastName) * 2
                    + ($a->firstName <=> $b->firstName);
            },
        );

        $rows = [];
        foreach ($members as $lidnr => $member) {
            $rows[] = [
                'member' => $member,
                'reasons' => $reasons[$lidnr],
            ];
        }

        $bulkRenewalShortcuts['expiring_active'] = array_values(
            array_unique($bulkRenewalShortcuts['expiring_active']),
        );
        $bulkRenewalShortcuts['expiring_non_active'] = array_values(
            array_unique($bulkRenewalShortcuts['expiring_non_active']),
        );

        return [
            'days' => $days,
            'rows' => $rows,
            'bulk_renewal_shortcuts' => $bulkRenewalShortcuts,
        ];
    }

    /**
     * Whether this address already belongs to someone else (a member or an applicant).
     *
     * A renewal may change the address it is sent to, and two records with the same address cannot both be reached,
     * so the form refuses one that is taken.
     */
    public function emailBelongsToSomeoneElse(
        string $email,
        MemberModel $member,
    ): bool {
        if ($email === $member->email) {
            return false;
        }

        return $this->memberRepository->hasMemberWith($email)
            || $this->prospectiveMemberRepository->hasMemberWith($email);
    }

    /**
     * Renew a member (with existing membership type).
     * Currently only used for renewal links.
     */
    public function renewMember(
        MemberModel $member,
        RenewalLinkModel $renewalLink,
        DateTimeImmutable $newExpiration,
    ): MemberModel {
        $member->changedOn = new DateTimeImmutable();

        $renewalLink->used = true;
        $this->actionLinkRepository->persist($renewalLink);
        $this->renewalService->sendRenewalSuccessEmail($renewalLink);

        $renewalAudit = AuditRenewalModel::fromRenewalLink($renewalLink);
        $renewalAudit->newExpiration = $newExpiration;
        $this->addAuditEntry(
            $member,
            $renewalAudit,
        );

        $newMembership = new MembershipModel(
            member: $member,
            type: $member->getCurrentOrLastMembership()->type,
            startDate: $member->getCurrentOrLastMembership()->endDate,
            endDate: $newExpiration,
        );
        $member->addMembership($newMembership);

        $this->memberRepository->persist($member);

        return $member;
    }

    /**
     * The member an audit entry is attributed to.
     *
     * Security::getUser() returns whatever the firewall authenticated, which on this side is a member's own account;
     * the register records the member behind it, because that is who performed the action. A command run from the
     * console has no member.
     */
    private function auditUser(): ?MemberModel
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return null;
        }

        return $this->memberRepository->find($user->member->lidnr);
    }
}
