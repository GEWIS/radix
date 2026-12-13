<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingLocalDetails;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

/**
 * Time and place for the upcoming ALV.
 */
class MeetingLocalDetailsFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    #[Override]
    public function load(ObjectManager $manager): void
    {
        $details = new MeetingLocalDetails();
        $details->setMeeting($this->getReference(
            'meeting-gmm-upcoming',
            Meeting::class,
        ));
        $details->startTime = new DateTimeImmutable('20:00');
        $details->location = 'Auditorium 4';

        $manager->persist($details);
        $manager->flush();
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [ProjectionReferenceFixture::class];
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
