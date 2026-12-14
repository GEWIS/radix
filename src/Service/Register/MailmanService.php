<?php

declare(strict_types=1);

namespace App\Service\Register;

use App\Entity\Register\AuditMailingListMembership;
use App\Entity\Register\Enums\ConfigNamespaces;
use App\Entity\Register\Enums\MailingListMemberAction;
use App\Entity\Register\Enums\MailingListMemberOrigin;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\MailmanMailingList;
use App\Repository\Register\AuditEntryRepository;
use App\Repository\Register\MailingListMemberRepository;
use App\Repository\Register\MailingListRepository;
use App\Repository\Register\MailmanMailingListRepository;
use App\Repository\Register\MemberRepository;
use App\Service\Application\Config;
use DateInterval;
use DateTimeImmutable;
use LogicException;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_flip;
use function array_map;
use function in_array;
use function json_decode;
use function json_last_error_msg;
use function json_validate;
use function rawurlencode;
use function sprintf;

class MailmanService
{
    private const string MM_ROLE_NONMEMBER = 'nonmember';
    private const string MM_ROLE_MEMBER = 'member';
    private const string MM_ROLE_MODERATOR = 'moderator';
    private const string MM_ROLE_OWNER = 'owner';

    private const string MM_DELIVERYMODE_REGULAR = 'regular';
    private const string MM_DELIVERYMODE_DIGESTS_MIME = 'mime_digests';
    private const string MM_DELIVERYMODE_DIGESTS_PLAIN = 'plaintext_digests';
    private const string MM_DELLIVERYMODE_DIGESTS_SUMMARY = 'summary_digests';

    private const string MM_DELIVERYSTATUS_ENABLED = 'enabled';
    private const string MM_DELIVERYSTATUS_DISABLED_BY_USER = 'by_user';
    private const string MM_DELIVERYSTATUS_DISABLED_BY_BOUNCES = 'by_bounces';
    private const string MM_DELIVERYSTATUS_DISABLED_BY_MODERATOR = 'by_moderator';

    public function __construct(
        private readonly MailingListRepository $mailingListRepository,
        private readonly MailmanMailingListRepository $mailmanMailingListRepository,
        private readonly MailingListMemberRepository $mailingListMemberRepository,
        private readonly MemberRepository $memberRepository,
        private readonly Config $configService,
        private readonly AuditEntryRepository $auditEntryRepository,
        private readonly HttpClientInterface $httpClient,
        #[Autowire(env: 'MAILMAN_API_ENDPOINT')]
        private readonly string $endpoint,
        #[Autowire(env: 'MAILMAN_API_VERSION')]
        private readonly string $version,
        #[Autowire(env: 'MAILMAN_API_USERNAME')]
        private readonly string $username,
        #[Autowire(env: 'MAILMAN_API_PASSWORD')]
        private readonly string $password,
    ) {
    }

    /**
     * @param array<string, mixed>|null $data
     *
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException
     */
    private function performMailmanRequest(
        string $uri,
        string $method = Request::METHOD_GET,
        ?array $data = null,
    ): array {
        $options = [
            'auth_basic' => [
                $this->username,
                $this->password,
            ],
            'timeout' => 600,
        ];

        // Data encoding is automatically set to `application/x-www-form-urlencoded` for "POST"-like requests.
        switch ($method) {
            case Request::METHOD_GET:
                $options['query'] = $data ?? [];
                break;
            case Request::METHOD_POST:
            case Request::METHOD_DELETE:
            case Request::METHOD_PATCH:
                if (null !== $data) {
                    $options['body'] = $data;
                }

                break;
        }

        // The client is lazy, so both the status code and the body have to be pulled before we know whether the
        // request actually made it to Mailman.
        try {
            $response = $this->httpClient->request(
                $method,
                $this->endpoint . $uri,
                $options,
            );

            $statusCode = $response->getStatusCode();
            // We want to try to parse everything that returned a 2xx status code, so suppress the client's own
            // exceptions on 3xx/4xx/5xx and decide below.
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Failed to send request: ' . $e->getMessage());
        }

        if (
            200 > $statusCode
            || 300 <= $statusCode
        ) {
            throw new RuntimeException('Request failed with status code: ' . $statusCode);
        }

        // If the body is empty, return empty array (e.g. for 204 status code).
        if ('' === $body) {
            return [];
        }

        if (!json_validate($body)) {
            throw new RuntimeException('Failed to parse JSON response: ' . json_last_error_msg());
        }

        return json_decode(
            $body,
            true,
        );
    }

    /**
     * Acquire sync lock.
     *
     * A global lock on the mail list administration, so that concurrent syncs between the register and Mailman
     * cannot run.
     */
    private function acquireSyncLock(
        int $retries = 3,
        bool $renew = false,
    ): void {
        if (0 === $retries) {
            throw new RuntimeException('Unable to acquire sync lock for Mailman sync: timeout.');
        }

        if (
            $this->isSyncLocked()
            && !$renew
        ) {
            throw new RuntimeException('Unable to acquire sync lock for Mailman sync: locked by other process.');
        }

        if (
            !$this->isSyncLocked()
            && $renew
        ) {
            throw new RuntimeException('Unable to renew sync lock for Mailman sync: currently unlocked.');
        }

        $this->configService->setConfig(
            ConfigNamespaces::DatabaseMailman,
            'locked',
            new DateTimeImmutable()->modify('+23 hours'),
        );

        if ($this->isSyncLocked()) {
            return;
        }

        $this->acquireSyncLock($retries - 1);
    }

    /**
     * Release sync lock.
     *
     * Release the sync lock once the sync between the register and Mailman has finished.
     */
    private function releaseSyncLock(): void
    {
        $this->configService->setConfig(
            ConfigNamespaces::DatabaseMailman,
            'locked',
            new DateTimeImmutable(),
        );
    }

    /**
     * Get state of sync lock.
     */
    public function isSyncLocked(): bool
    {
        return $this->configService->getConfig(
            ConfigNamespaces::DatabaseMailman,
            'locked',
        ) > new DateTimeImmutable();
    }

    /**
     * Sync the mailing list membership of all mailing lists, even those without an associated Mailman list, to
     * keep the code throughout the application the same.
     */
    public function syncMembership(
        OutputInterface $output = new NullOutput(),
        bool $dryRun = false,
    ): void {
        $output->writeln('Processing pending memberships for Mailman mailing lists:');

        $this->assertMailmanHealthy();

        $this->acquireSyncLock();

        $lists = $this->mailingListRepository->findAll();

        foreach ($lists as $list) {
            if (!$list->isOnMailman()) {
                continue;
            }

            $this->acquireSyncLock(renew: true);
            $this->syncMembershipSingle(
                $list,
                $output,
                $dryRun,
            );
        }

        $this->configService->setConfig(
            ConfigNamespaces::DatabaseMailman,
            'lastSync',
            new DateTimeImmutable(),
        );

        $this->releaseSyncLock();
    }

    /**
     * Sync the membership of a mailing list.
     */
    private function syncMembershipSingle(
        MailingList $dbList,
        OutputInterface $output,
        bool $dryRun,
    ): void {
        $dbMemberships = $dbList->getMailingListMemberships();

        $output->writeln(
            sprintf(
                '-> Syncing membership changes for <info>%s</info> (%s)',
                $dbList->name,
                $dbList->mailmanList->mailmanId,
            ),
            OutputInterface::VERBOSITY_VERBOSE,
        );

        $verifyTime = new DateTimeImmutable()->sub(new DateInterval('P1D'));

        $listId = $dbList->mailmanList->mailmanId;
        $knownMembers = $this->getMailmanListSubscriberEmails($listId);

        // Phase 1: Sync all pending changes from DB side
        // The order matters; deletions are processed first, because both can be true at the same time
        // (e.g. when changing email addresses twice)
        foreach ($dbMemberships as $mailingListMember) {
            if (
                $mailingListMember->toBeDeleted
                || null === $mailingListMember->member
            ) {
                $this->unsubscribeMemberFromMailingList(
                    mailingListMember: $mailingListMember,
                    output: $output,
                    dryRun: $dryRun,
                );
            } elseif ($mailingListMember->toBeCreated) {
                $this->subscribeMemberToMailingList(
                    mailingListMember: $mailingListMember,
                    output: $output,
                    dryRun: $dryRun,
                );
            } elseif ($mailingListMember->lastSyncOn < $verifyTime) {
                $this->verifyMemberOnMailingList(
                    mailingListMember: $mailingListMember,
                    output: $output,
                    dryRun: $dryRun,
                    knownMembers: $knownMembers,
                );
            }
        }

        // Phase 2: once per 24 hours
        if ($dbList->mailmanList->lastCheck > $verifyTime) {
            return;
        }

        $this->fullCheckMailmanList(
            mailingList: $dbList,
            output: $output,
            dryRun: $dryRun,
        );
    }

    private function isMailmanHealthy(): bool
    {
        try {
            $data = $this->performMailmanRequest('system/versions');
        } catch (RuntimeException) {
            return false;
        }

        return isset($data['api_version']) && $data['api_version'] === $this->version;
    }

    private function assertMailmanHealthy(): void
    {
        $this->isMailmanHealthy() ||
            throw new RuntimeException('Mailman API is not healthy when performing mailman operation');
    }

    /**
     * @return array{
     *     mailmanLastFetch: ?DateTimeImmutable,
     *     mailmanLastFetchOverdue: bool,
     *     mailmanLastSync: ?DateTimeImmutable,
     * }
     */
    public function getStatusFigures(): array
    {
        $lastFetch = $this->getLastFetchTime();
        $rawLastSync = $this->configService->getConfig(
            ConfigNamespaces::DatabaseMailman,
            'lastSync',
            null,
        );

        $lastSync = $rawLastSync instanceof DateTimeImmutable
            ? $rawLastSync
            : null;

        return [
            'mailmanLastFetch' => $lastFetch,
            'mailmanLastFetchOverdue' => self::isOverdue($lastFetch),
            'mailmanLastSync' => $lastSync,
        ];
    }

    /**
     * @return array<array-key,array{
     *     display_name: string,
     *     list_id: string,
     * }>
     */
    private function getAllListsFromMailman(): array
    {
        $lists = $this->performMailmanRequest('lists');

        if (
            isset($lists['total_size'])
            && 0 !== $lists['total_size']
        ) {
            return array_map(
                static fn ($list) => [
                    'list_id' => $list['list_id'],
                    'display_name' => $list['display_name'],
                ],
                $lists['entries'],
            );
        }

        return [];
    }

    /**
     * Fetch the mailing lists from Mailman and import them into the MailmanMailingList model in the register.
     */
    public function fetchMailingLists(): void
    {
        $lists = $this->getAllListsFromMailman();

        foreach ($lists as $list) {
            $l = $this->mailmanMailingListRepository->find($list['list_id']);

            if (null === $l) {
                $l = new MailmanMailingList();
            }

            $l->name = $list['display_name'];
            $l->mailmanId = $list['list_id'];
            $l->setLastSeen();

            $this->mailmanMailingListRepository->persist($l);
        }
    }

    public function getMailingList(string $mailmanId): ?MailmanMailingList
    {
        return $this->mailmanMailingListRepository->find($mailmanId);
    }

    /**
     * Get mailing lists; only the recently seen ones by default.
     *
     * @return MailmanMailingList[]
     */
    public function getMailingLists(bool $activeOnly = true): array
    {
        if (false === $activeOnly) {
            return $this->mailmanMailingListRepository->findAll();
        }

        return $this->mailmanMailingListRepository->findActive();
    }

    /**
     * Get the time of the last successful Mailman sync (one that fetched at least one list).
     */
    public function getLastFetchTime(): ?DateTimeImmutable
    {
        return $this->mailmanMailingListRepository->getLastFetchTime();
    }

    /**
     * Whether a fetch that last succeeded at this time is overdue.
     *
     * The time is a parameter, because the caller has already read it from the entity.
     */
    private static function isOverdue(?DateTimeImmutable $lastFetch): bool
    {
        if (null === $lastFetch) {
            return true;
        }

        return $lastFetch < new DateTimeImmutable()->sub(new DateInterval('PT1H5M'));
    }

    /**
     * Subscribe a member to a mailing list.
     *
     * Subscriptions must be created one at a time: the Mailman API has no mass-subscribe functionality. See
     * https://gitlab.com/mailman/mailman/-/issues/419 for the open issue.
     */
    private function subscribeMemberToMailingList(
        MailingListMember $mailingListMember,
        OutputInterface $output,
        bool $dryRun,
    ): void {
        $member = $mailingListMember->member;
        $listId = $mailingListMember->mailingList->mailmanList->mailmanId;

        $data = [
            'list_id' => $listId,
            'subscriber' => $mailingListMember->email,
            'display_name' => $member->getFullName(),
            'role' => self::MM_ROLE_MEMBER,
            'pre_verified' => true,
            'pre_confirmed' => true,
            'pre_approved' => true,
            // Mailman's own welcome message is never wanted: a subscription here follows from something the
            // association already told the member about (a registration, a renewal, a change they requested), and
            // the mail Mailman would send says none of that.
            'send_welcome_message' => false,
            'delivery_mode' => self::MM_DELIVERYMODE_REGULAR,
            'delivery_status' => self::MM_DELIVERYSTATUS_ENABLED,
        ];

        $output->writeln(
            sprintf(
                '--> Subscribing %s to %s',
                $data['subscriber'],
                $data['list_id'],
            ),
            OutputInterface::VERBOSITY_VERY_VERBOSE,
        );

        if ($dryRun) {
            return;
        }

        $mailingListMember->setLastSyncOn();
        $response = $this->performMailmanRequest(
            uri: 'members',
            method: Request::METHOD_POST,
            data: $data,
        );

        // An empty response means success: Mailman replies 201 with an empty body, and any other status would
        // have thrown above.
        if ([] === $response) {
            $mailingListMember->lastSyncSuccess = true;
            $mailingListMember->toBeCreated = false;
        } else {
            $mailingListMember->lastSyncSuccess = false;
        }

        $this->mailingListMemberRepository->persist($mailingListMember);
    }

    private function unsubscribeMemberFromMailingList(
        MailingListMember $mailingListMember,
        OutputInterface $output,
        bool $dryRun,
    ): void {
        $listId = $mailingListMember->mailingList->mailmanList->mailmanId;

        $data = [
            'list_id' => $listId,
            'subscriber' => $mailingListMember->email,
            'role' => self::MM_ROLE_MEMBER,
        ];

        $response = $this->performMailmanRequest(
            'members/find',
            data: $data,
        );

        // There should be at most one entry
        if (1 < $response['total_size']) {
            throw new RuntimeException(
                sprintf(
                    'Found more than one member %s with role %s on list %s',
                    $data['subscriber'],
                    $data['role'],
                    $data['list_id'],
                ),
            );
        }

        $output->writeln(
            sprintf(
                '--> Removing %s from %s',
                $data['subscriber'],
                $data['list_id'],
            ),
            OutputInterface::VERBOSITY_VERY_VERBOSE,
        );

        if ($dryRun) {
            return;
        }

        $member = $mailingListMember->member;

        if (
            null !== $member
            && false === $mailingListMember->toBeDeleted
        ) {
            $this->auditEntryRepository->persist(
                AuditMailingListMembership::create(
                    MailingListMemberAction::Remove,
                    MailingListMemberOrigin::SyncMailman,
                    $member,
                    $mailingListMember->mailingList,
                    $mailingListMember->email,
                ),
            );
        }

        if (1 === $response['total_size']) {
            $memberId = $response['entries'][0]['member_id'];

            $this->performMailmanRequest(
                'members/' . rawurlencode($memberId),
                method: Request::METHOD_DELETE,
            );
        }

        $this->mailingListMemberRepository->remove($mailingListMember);
    }

    /**
     * Verify that the member is still on the given mailing list and, if not, remove the MailingListMember record.
     *
     * @param string[] $knownMembers A list of email addresses guaranteed to be on the list
     */
    private function verifyMemberOnMailingList(
        MailingListMember $mailingListMember,
        OutputInterface $output,
        bool $dryRun,
        array $knownMembers,
    ): void {
        if (!$mailingListMember->mailingList->isOnMailman()) {
            throw new LogicException('Cannot verify mailing list subscription for non-mailman list');
        }

        $listId = $mailingListMember->mailingList->mailmanList->mailmanId;

        if (
            in_array(
                $mailingListMember->email,
                $knownMembers,
            )
        ) {
            $mailingListMember->setLastSyncOn();
            $this->mailingListMemberRepository->persist($mailingListMember);

            return;
        }

        $output->writeln(
            sprintf(
                '--> %s is not in the list of known members of %s, verifying in mailman',
                $mailingListMember->email,
                $listId,
            ),
            OutputInterface::VERBOSITY_VERY_VERBOSE,
        );

        $data = [
            'list_id' => $listId,
            'subscriber' => $mailingListMember->email,
            'role' => self::MM_ROLE_MEMBER,
        ];

        $response = $this->performMailmanRequest(
            'members/find',
            data: $data,
        );

        // There should be at most one entry
        if (1 < $response['total_size']) {
            throw new RuntimeException(
                sprintf(
                    'Found more than one member %s with role %s on list %s',
                    $data['subscriber'],
                    $data['role'],
                    $data['list_id'],
                ),
            );
        }

        if (1 === $response['total_size']) {
            $mailingListMember->setLastSyncOn();
            $this->mailingListMemberRepository->persist($mailingListMember);

            return;
        }

        $output->writeln(
            sprintf(
                '--> %s has disappeared from %s, removing db entry',
                $data['subscriber'],
                $data['list_id'],
            ),
            OutputInterface::VERBOSITY_VERY_VERBOSE,
        );

        if ($dryRun) {
            return;
        }

        $member = $mailingListMember->member;

        if (
            null !== $member
            && false === $mailingListMember->toBeDeleted
        ) {
            $this->auditEntryRepository->persist(
                AuditMailingListMembership::create(
                    MailingListMemberAction::Remove,
                    MailingListMemberOrigin::SyncMailman,
                    $member,
                    $mailingListMember->mailingList,
                    $mailingListMember->email,
                ),
            );
        }

        $this->mailingListMemberRepository->remove($mailingListMember);
    }

    /**
     * Process Mailman subscribers that are new or unknown to the register: known members are added to the
     * database, unknown emails are removed from the list.
     */
    private function fullCheckMailmanList(
        MailingList $mailingList,
        OutputInterface $output,
        bool $dryRun,
    ): void {
        $mmList = $mailingList->mailmanList;
        $membersDB = $mailingList->getMailingListMemberships();
        $listId = $mailingList->mailmanList->mailmanId;

        $memberEmails = array_flip(array_map(
            static fn (MailingListMember $member): string => $member->email,
            $membersDB->toArray(),
        ));

        $entries = $this->getMailmanListSubscriberEntries($listId);
        foreach ($entries as $entry) {
            if (isset($memberEmails[$entry['email']])) {
                continue;
            }

            $foundMember = $this->memberRepository->findByEmail($entry['email']);

            if (null === $foundMember) {
                $output->writeln(
                    sprintf(
                        '--> Removing unknown email %s from %s',
                        $entry['email'],
                        $listId,
                    ),
                    OutputInterface::VERBOSITY_VERY_VERBOSE,
                );

                if (!$dryRun) {
                    $this->performMailmanRequest(
                        'members/' . rawurlencode($entry['member_id']),
                        method: Request::METHOD_DELETE,
                    );
                }
            } else {
                $output->writeln(
                    sprintf(
                        '--> Found %s on %s, updating database',
                        $entry['email'],
                        $listId,
                    ),
                    OutputInterface::VERBOSITY_VERY_VERBOSE,
                );

                if (!$dryRun) {
                    $this->auditEntryRepository->persist(
                        AuditMailingListMembership::create(
                            MailingListMemberAction::Add,
                            MailingListMemberOrigin::SyncMailman,
                            $foundMember,
                            $mailingList,
                            $entry['email'],
                        ),
                    );

                    $mailingListMember = new MailingListMember();
                    $mailingListMember->mailingList = $mailingList;
                    $mailingListMember->setMember($foundMember);
                    $mailingListMember->email = $entry['email'];
                    $mailingListMember->toBeCreated = false;
                    $this->mailingListMemberRepository->persist($mailingListMember);
                }
            }
        }

        if ($dryRun) {
            return;
        }

        $mmList->setLastCheck();
        $this->mailmanMailingListRepository->persist($mmList);
    }

    /**
     * Get all current subscribers of a Mailman list.
     *
     * @return array<array-key,array{
     *  email: string,
     *  list_id : string,
     *  member_id: string,
     *  role: string,
     * }>
     */
    private function getMailmanListSubscriberEntries(string $listId): array
    {
        $data = [
            'list_id' => $listId,
            'role' => self::MM_ROLE_MEMBER,
        ];

        // By default this response is not paginated, which is what we want here
        $response = $this->performMailmanRequest(
            'members/find',
            data: $data,
        );

        if ($response['total_size'] > 0) {
            return $response['entries'];
        }

        return [];
    }

    /**
     * Get all email addresses currently subscribed to a given Mailman list.
     *
     * @return string[]
     */
    private function getMailmanListSubscriberEmails(string $listId): array
    {
        return array_map(
            static fn (array $entry) => $entry['email'],
            $this->getMailmanListSubscriberEntries($listId),
        );
    }
}
