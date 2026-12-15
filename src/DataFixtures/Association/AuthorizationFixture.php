<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\Entity\Association\Authorization;
use App\Entity\Association\Meeting;
use App\Entity\Association\Member;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

/**
 * A valid and a revoked authorization for the furthest upcoming GMM, so the member page, the received count, and the
 * admin tables have data.
 */
class AuthorizationFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    #[Override]
    public function load(ObjectManager $manager): void
    {
        $gmmNumber = $this->getReference(
            'meeting-gmm-upcoming-2',
            Meeting::class,
        )->number;

        $valid = new Authorization();
        $valid->authorizer = $this->getReference(
            'member-8010',
            Member::class,
        );
        $valid->recipient = $this->getReference(
            'member-8005',
            Member::class,
        );
        $valid->meetingNumber = $gmmNumber;
        $valid->createdAt = new DateTimeImmutable('-3 days');

        $manager->persist($valid);

        $revoked = new Authorization();
        $revoked->authorizer = $this->getReference(
            'member-8011',
            Member::class,
        );
        $revoked->recipient = $this->getReference(
            'member-8005',
            Member::class,
        );
        $revoked->meetingNumber = $gmmNumber;
        $revoked->createdAt = new DateTimeImmutable('-2 days');
        $revoked->revokedAt = new DateTimeImmutable('-1 day');

        $manager->persist($revoked);
        $manager->flush();
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            ProjectionReferenceFixture::class,
            ProjectionReferenceFixture::class,
        ];
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
