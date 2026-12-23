<?php

declare(strict_types=1);

namespace App\DataFixtures\User;

use App\DataFixtures\Association\ProjectionReferenceFixture;
use App\Entity\Association\Member;
use App\Entity\User\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

class UserFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    #[Override]
    public function load(ObjectManager $manager): void
    {
        // Every member the replay produced gets an account, rather than a fixed run of numbers: the population is
        // numbered in blocks with gaps between them, and a gap is not a member to make an account for.
        foreach ($manager->getRepository(Member::class)->findAll() as $member) {
            $lidnr = $member->lidnr;

            $user = new User();
            $user->lidnr = $lidnr;
            $user->member = $member;

            $manager->persist($user);
            $this->addReference(
                'user-' . $lidnr,
                $user,
            );
        }

        $manager->flush();
    }

    /**
     * @return array<array-key, class-string<Fixture>>
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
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
