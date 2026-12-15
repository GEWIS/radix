<?php

declare(strict_types=1);

namespace App\Service\Photo;

use App\Entity\Photo\BodyTag;
use App\Entity\Photo\MemberTag;
use App\Entity\Photo\Photo;
use App\Entity\Photo\Tag;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\Photo\BodyTagRepository;
use App\Repository\Photo\MemberTagRepository;
use App\Repository\User\UserSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates and removes photo tags. Authorization (who may tag or remove which tag, including the graduate rule) is
 * decided by {@see \App\Security\Photo\PhotoVoter} and {@see \App\Security\Photo\TagVoter}; this service only enforces
 * the data rules: the member or body must exist and must not already be tagged on the photo.
 */
final readonly class TagService
{
    public function __construct(
        private MemberRepository $memberRepository,
        private BodyRepository $bodyRepository,
        private MemberTagRepository $memberTagRepository,
        private BodyTagRepository $bodyTagRepository,
        private UserSettingsRepository $userSettingsRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Tag a member on a photo, optionally at a point. Returns null when the member does not exist, has opted out of
     * being tagged, or is already tagged on the photo, so tagging stays idempotent. Invalid coordinates make
     * {@see Tag::setPosition()} throw.
     */
    public function addMemberTag(
        Photo $photo,
        int $lidnr,
        ?float $x,
        ?float $y,
    ): ?MemberTag {
        $member = $this->memberRepository->find($lidnr);
        if (
            null === $member
            || null !== $this->memberTagRepository->findTag(
                (int) $photo->id,
                $lidnr,
            )
            || ($this->userSettingsRepository->find($lidnr)->photoTaggingOptOut ?? false)
        ) {
            return null;
        }

        $tag = new MemberTag();
        $tag->photo = $photo;
        $tag->member = $member;
        $tag->setPosition(
            $x,
            $y,
        );

        $this->entityManager->persist($tag);
        $this->entityManager->flush();

        return $tag;
    }

    /**
     * Tag a body on a photo, optionally at a point. Returns null when the body is not active or is already tagged.
     */
    public function addBodyTag(
        Photo $photo,
        int $bodyId,
        ?float $x,
        ?float $y,
    ): ?BodyTag {
        $body = $this->bodyRepository->findActiveById($bodyId);
        if (
            null === $body
            || null !== $this->bodyTagRepository->findTag(
                (int) $photo->id,
                $bodyId,
            )
        ) {
            return null;
        }

        $tag = new BodyTag();
        $tag->photo = $photo;
        $tag->body = $body;
        $tag->setPosition(
            $x,
            $y,
        );

        $this->entityManager->persist($tag);
        $this->entityManager->flush();

        return $tag;
    }

    public function removeTag(Tag $tag): void
    {
        $this->entityManager->remove($tag);
        $this->entityManager->flush();
    }
}
