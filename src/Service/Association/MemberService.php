<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Address as ProjectionAddress;
use App\Entity\Association\MailingList as ProjectionMailingList;
use App\Entity\Association\MailingListMember as ProjectionMailingListMember;
use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Register\Address as RegisterAddress;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\MailingListMember as RegisterMailingListMember;
use App\Entity\Register\Member as RegisterMember;
use App\Repository\Register\MemberRepository;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_diff;
use function array_filter;
use function array_map;
use function count;

class MemberService
{
    public function __construct(
        private readonly MemberRepository $memberRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
    ) {
    }

    /**
     * Export members.
     *
     * Progress is reported through the callback rather than written to the console here, so that the service stays
     * usable outside of a command.
     *
     * @param (Closure(int $current, int $total): void)|null $onProgress
     */
    public function generate(?Closure $onProgress = null): void
    {
        $memberCollection = $this->memberRepository->findAll();
        $total = count($memberCollection);

        $num = 0;
        foreach ($memberCollection as $member) {
            if (0 === $num++ % 20) {
                $this->emWeb->flush();
                $this->emWeb->clear();

                if (null !== $onProgress) {
                    $onProgress($num, $total);
                }
            }

            $this->generateMember($member);
        }

        $this->emWeb->flush();
        $this->emWeb->clear();
    }

    public function generateMember(RegisterMember $member): void
    {
        $repo = $this->emWeb->getRepository(ProjectionMember::class);
        $projectionMember = $repo->find($member->lidnr);

        if (null === $projectionMember) {
            $projectionMember = new ProjectionMember();
        }

        $projectionMember->lidnr = $member->lidnr;
        $projectionMember->email = $member->email;
        $projectionMember->lastName = $member->lastName;
        $projectionMember->middleName = $member->middleName;
        $projectionMember->initials = $member->initials;
        $projectionMember->firstName = $member->firstName;
        $projectionMember->generation = $member->getGeneration();
        $projectionMember->type = $member->getCurrentOrLastMembership()->type ?? MembershipTypes::Graduate;
        $projectionMember->study = $member->study;
        $projectionMember->membershipEndsOn = $member->getMembershipEndsOn();
        $projectionMember->expiration = $member->getExpiration();
        $projectionMember->birth = $member->birth;
        $projectionMember->changedOn = $member->changedOn;
        $projectionMember->supremum = $member->supremum;
        $projectionMember->hidden = $member->hidden;
        $projectionMember->deleted = $member->deleted;

        foreach ($member->getAddresses() as $address) {
            $this->generateAddress(
                $address,
                $projectionMember,
            );
        }

        $this->generateLists(
            $member,
            $projectionMember,
        );
        $this->emWeb->persist($projectionMember);
    }

    public function generateLists(
        RegisterMember $member,
        ProjectionMember $projectionMember,
    ): void {
        $projectionListRepo = $this->emWeb->getRepository(ProjectionMailingList::class);

        $projectionLists = array_map(
            static function ($list) {
                return $list->mailingList->name;
            },
            $projectionMember->getMailingListMemberships()->toArray(),
        );
        $email = $projectionMember->email;
        $lists = array_map(
            static function ($list) {
                return $list->mailingList->name;
            },
            array_filter(
                $member->getMailingListMemberships()->toArray(),
                static function (RegisterMailingListMember $list) use ($email) {
                    return !$list->toBeDeleted && $list->email === $email;
                },
            ),
        );

        foreach (
            array_diff(
                $lists,
                $projectionLists,
            ) as $list
        ) {
            $projectionList = $projectionListRepo->find($list);

            if (null === $projectionList) {
                throw new LogicException('mailing list missing from the projection');
            }

            // A membership only reaches here when the address it was entered with equals the member's own, and a
            // membership always has one, so the member has one too.
            if (null === $email) {
                throw new LogicException('mailing list membership without an e-mail address');
            }

            $projectionMailingListMember = new ProjectionMailingListMember();
            $projectionMailingListMember->mailingList = $projectionList;
            $projectionMailingListMember->email = $email;

            $projectionMember->addList($projectionMailingListMember);
            $this->emWeb->persist($projectionList);
        }

        foreach (
            array_diff(
                $projectionLists,
                $lists,
            ) as $list
        ) {
            $projectionList = $projectionListRepo->find($list);

            if (null === $projectionList) {
                throw new LogicException('mailing list missing from the projection');
            }

            foreach ($projectionMember->getMailingListMemberships() as $projectionMLM) {
                // NOTE: $list is a mailing list name while getMailingList() is a MailingList, so this never matches
                // and a membership that disappeared from the register is never removed from the projection.
                if ($projectionMLM->mailingList !== $list) {
                    continue;
                }

                $this->emWeb->remove($projectionMLM);
            }
        }
    }

    public function generateAddress(
        RegisterAddress $address,
        ?ProjectionMember $projectionMember = null,
    ): void {
        $addrRepo = $this->emWeb->getRepository(ProjectionAddress::class);

        if (null === $projectionMember) {
            $projectionMember = $this->emWeb->getRepository(ProjectionMember::class)
                ->find($address->getMember()->lidnr);
            if (null === $projectionMember) {
                throw new LogicException('Address without member');
            }
        }

        $projectionAddress = $addrRepo->find([
            'member' => $projectionMember->lidnr,
            'type' => $address->type,
        ]);

        if (null === $projectionAddress) {
            $projectionAddress = new ProjectionAddress();
        }

        $projectionAddress->type = $address->type;
        $projectionAddress->country = $address->country;
        $projectionAddress->street = $address->street;
        $projectionAddress->number = $address->number;
        $projectionAddress->postalCode = $address->postalCode;
        $projectionAddress->city = $address->city;
        $projectionAddress->phone = $address->phone;
        $projectionMember->addAddress($projectionAddress);
        $this->emWeb->persist($projectionAddress);
    }

    /**
     * Take a member out of the projection, because the register has taken them out of the register.
     *
     * The database cascades the rest: what cannot outlive a member declares `ON DELETE CASCADE`, what names one only
     * for attribution `ON DELETE SET NULL`. Traversing the graph here would mean knowing every corner of the website
     * and leaving orphans the day a new one is added. The unit of work does not learn what the database took, so this
     * runs at the end of a removal.
     *
     * Rows that record a decision keep a plain foreign key, so a member the association decided something about
     * cannot be removed at all; {@see \App\Repository\Register\MemberRepository::canRemove()} keeps them out of
     * here, and the constraint is the backstop.
     */
    public function deleteMember(RegisterMember $member): void
    {
        $projectionMember = $this->emWeb->getRepository(ProjectionMember::class)
            ->find($member->lidnr);

        if (null === $projectionMember) {
            return;
        }

        $this->emWeb->remove($projectionMember);
    }

    public function deleteAddress(RegisterAddress $address): void
    {
        $repo = $this->emWeb->getRepository(ProjectionAddress::class);

        $projectionAddress = $repo->find([
            'member' => $address->getMember()->lidnr,
            'type' => $address->type,
        ]);

        if (null === $projectionAddress) {
            return;
        }

        $this->emWeb->remove($projectionAddress);
    }
}
