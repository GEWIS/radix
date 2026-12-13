<?php

declare(strict_types=1);

namespace App\ViewModel\Register;

use App\Entity\Register\AuditEntry;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Member;
use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;
use function in_array;

/**
 * The member page: the member themselves, plus everything about them that the page cannot read from the entity.
 *
 * The two flags determine whether the page shows the actions next to the membership; both are checks on what is still
 * possible for this member, which is why they are computed once here instead of in the markup.
 */
final readonly class MemberProfile
{
    /**
     * @param AuditEntryRow[] $notes
     */
    private function __construct(
        public Member $member,
        public ?DateTimeInterface $membershipEndsOn,
        public bool $canChangeMembershipType,
        public bool $canExtend,
        public array $notes,
    ) {
    }

    public static function fromMember(
        Member $member,
        TranslatorInterface $translator,
    ): self {
        // The last membership rather than the current one: a membership that has been renewed already is what the
        // next change would apply to.
        $lastMembership = $member->getLastMembership();

        return new self(
            $member,
            $member->getMembershipEndDate(),
            null !== $lastMembership
                && MembershipTypes::Honorary !== $lastMembership->type,
            // Only the types that have to be renewed by hand can be extended, and only once less than a year of the
            // membership is left: the extension always lands on the first of July after the current expiration.
            null !== $lastMembership
                && $member->getExpiration() < new DateTimeImmutable('+1 year')
                && in_array(
                    $lastMembership->type,
                    [
                        MembershipTypes::External,
                        MembershipTypes::Graduate,
                    ],
                    true,
                ),
            array_map(
                static fn (AuditEntry $entry): AuditEntryRow => AuditEntryRow::fromEntry(
                    $entry,
                    $translator,
                ),
                $member->getAuditEntries()->toArray(),
            ),
        );
    }
}
