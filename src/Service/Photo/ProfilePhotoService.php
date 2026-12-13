<?php

declare(strict_types=1);

namespace App\Service\Photo;

use App\Entity\Association\Member;
use App\Entity\Photo\Photo;
use App\Entity\Photo\ProfilePhoto;
use App\Repository\Photo\HiddenPhotoRepository;
use App\Repository\Photo\MemberTagRepository;
use App\Repository\Photo\ProfilePhotoRepository;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A member may pick one of the photos they are tagged in as their profile photo. A member has at most one profile
 * photo, so setting a new one replaces the old. Setting one explicitly keeps it for a year.
 */
final readonly class ProfilePhotoService
{
    public function __construct(
        private MemberTagRepository $memberTagRepository,
        private ProfilePhotoRepository $profilePhotoRepository,
        private HiddenPhotoRepository $hiddenPhotoRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Set the member's profile photo, replacing any existing one. Returns false (and changes nothing) when the member
     * is not tagged in the photo or has hidden it, so a profile photo can only ever be one the member appears in and
     * has not hidden from their page.
     */
    public function setProfilePhoto(
        Photo $photo,
        Member $member,
    ): bool {
        if (
            null === $this->memberTagRepository->findTag(
                (int) $photo->id,
                $member->lidnr,
            )
            || null !== $this->hiddenPhotoRepository->findByMemberAndPhoto(
                $member,
                $photo,
            )
        ) {
            return false;
        }

        $this->removeProfilePhoto($member);

        $profilePhoto = new ProfilePhoto();
        $profilePhoto->photo = $photo;
        $profilePhoto->member = $member;
        $profilePhoto->dateTime = new DateTimeImmutable()->add(new DateInterval('P1Y'));
        $profilePhoto->explicit = true;

        $this->entityManager->persist($profilePhoto);
        $this->entityManager->flush();

        return true;
    }

    public function removeProfilePhoto(Member $member): void
    {
        $existing = $this->profilePhotoRepository->getProfilePhotoByLidnr($member->lidnr);
        if (null === $existing) {
            return;
        }

        $this->entityManager->remove($existing);
        $this->entityManager->flush();
    }
}
