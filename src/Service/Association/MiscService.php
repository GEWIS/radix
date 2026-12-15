<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\MailingList as ProjectionMailingList;
use App\Entity\Association\MailingListMember as ProjectionMailingListMember;
use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Register\MailingList as RegisterMailingList;
use App\Entity\Register\MailingListMember as RegisterMailingListMember;
use App\Repository\Register\MailingListRepository;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class MiscService
{
    public function __construct(
        private readonly MailingListRepository $mailingListRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
    ) {
    }

    /**
     * Generate the mailing lists themselves.
     *
     * The memberships of those lists are not generated here. A membership needs both its list and its member to be in
     * the projection already, and generating the members is what puts each of their memberships there, so a pass over
     * the memberships either runs before the members it needs, or after they have already been written.
     */
    public function generateLists(): void
    {
        foreach ($this->mailingListRepository->findAll() as $list) {
            $this->generateList($list);
        }

        $this->emWeb->flush();
    }

    /**
     * Generate a mailing list for usage in the projection.
     */
    public function generateList(RegisterMailingList $list): void
    {
        $repo = $this->emWeb->getRepository(ProjectionMailingList::class);
        $projectionList = $repo->find($list->name);

        if (null === $projectionList) {
            $projectionList = new ProjectionMailingList();
            $projectionList->name = $list->name;
        }

        $projectionList->setEnDescription($list->getEnDescription());
        $projectionList->setNlDescription($list->getNlDescription());

        $this->emWeb->persist($projectionList);
    }

    /**
     * Delete a mailing list if it exists.
     */
    public function deleteList(RegisterMailingList $list): void
    {
        $repo = $this->emWeb->getRepository(ProjectionMailingList::class);
        $projectionList = $repo->find($list->name);

        if (null === $projectionList) {
            return;
        }

        $this->emWeb->remove($projectionList);
    }

    /**
     * Generate a list membership for usage in the projection.
     */
    public function generateListMembership(RegisterMailingListMember $mailingListMember): void
    {
        $repo = $this->emWeb->getRepository(ProjectionMailingListMember::class);
        $projectionListMembership = $repo->find([
            'mailingList' => $mailingListMember->mailingList->name,
            'email' => $mailingListMember->email,
        ]);

        if (null === $projectionListMembership) {
            $projectionList = $this->emWeb->getRepository(ProjectionMailingList::class)
                ->find($mailingListMember->mailingList->name);

            if (null === $projectionList) {
                throw new LogicException('List membership without list');
            }

            $projectionMember = $this->emWeb->getRepository(ProjectionMember::class)
                ->find($mailingListMember->member->lidnr);

            if (null === $projectionMember) {
                throw new LogicException('List membership without member');
            }

            $projectionListMembership = new ProjectionMailingListMember();
            $projectionListMembership->mailingList = $projectionList;
            $projectionListMembership->member = $projectionMember;
            $projectionListMembership->email = $mailingListMember->email;
        }

        // There is no possibility of updating an entry, all values are a key

        $this->emWeb->persist($projectionListMembership);
    }

    /**
     * Delete list membership if it exists (both when deleting a row and when setting toBeDeleted=true).
     */
    public function deleteListMembership(RegisterMailingListMember $mailingListMember): void
    {
        $repo = $this->emWeb->getRepository(ProjectionMailingListMember::class);
        $projectionListMembership = $repo->find([
            'mailingList' => $mailingListMember->mailingList->name,
            'email' => $mailingListMember->email,
        ]);

        if (null === $projectionListMembership) {
            return;
        }

        $this->emWeb->remove($projectionListMembership);
    }
}
