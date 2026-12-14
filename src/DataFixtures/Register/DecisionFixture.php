<?php

declare(strict_types=1);

namespace App\DataFixtures\Register;

use App\DataFixtures\Member\MemberFixture;
use App\Entity\Register\Decision;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member as MemberModel;
use App\Entity\Register\SubDecision\BodyRegulation;
use App\Entity\Register\SubDecision\Discharge;
use App\Entity\Register\SubDecision\Foundation;
use App\Entity\Register\SubDecision\Installation;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

/**
 * Founds the bodies and installs the members that have to count as active body members.
 *
 * The meetings are created here rather than in {@see MeetingFixture} because a decision's identity is derived from
 * its meeting, and Doctrine can only resolve that derived identity when the meeting is created and flushed in the
 * same fixture as the decisions referring to it.
 */
class DecisionFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public const string REF_BODY_COMMITTEE = 'body-att';
    public const string REF_BODY_FRATERNITY = 'body-dis';

    #[Override]
    public function load(ObjectManager $manager): void
    {
        // Two board meetings after MeetingFixture's BV 1. The founding meeting is three years back: after everyone
        // installed had joined, and long enough ago that the installations count as current. The discharge meeting is
        // ten days back, after the misclassified member's membership had already expired.
        $founding = new Meeting();
        $founding->type = MeetingTypes::BV;
        $founding->setNumber(2);
        $founding->date = new DateTimeImmutable()->modify('-3 years');
        $manager->persist($founding);

        $discharge = new Meeting();
        $discharge->type = MeetingTypes::BV;
        $discharge->setNumber(3);
        $discharge->date = new DateTimeImmutable()->modify('-10 days');
        $manager->persist($discharge);

        // A fraternity may only be founded at a general members' meeting, and has been able to only there since the
        // Internal Regulations changed on 7 October 2021, so it gets a GMM of its own rather than sharing the board
        // meeting above.
        $gmm = new Meeting();
        $gmm->type = MeetingTypes::ALV;
        $gmm->setNumber(1);
        $gmm->date = new DateTimeImmutable()->modify('-3 years')->modify('+1 week');
        $manager->persist($gmm);

        $this->loadCommittee(
            $manager,
            $founding,
            $discharge,
        );
        $this->loadFraternity(
            $manager,
            $gmm,
        );

        $manager->flush();
    }

    /**
     * A committee, founded the way the regulations require: the board founds it, its chair submits the committee
     * regulations, and only then are members installed.
     */
    private function loadCommittee(
        ObjectManager $manager,
        Meeting $founding,
        Meeting $discharge,
    ): void {
        $body = $this->foundBody(
            $manager,
            $founding,
            1,
            'ATT',
            'Attention Test Committee',
            BodyTypes::Committee,
        );
        $this->addReference(
            self::REF_BODY_COMMITTEE,
            $body,
        );

        $chair = $this->getReference(
            MemberFixture::REF_MEMBER_ATTN_ORDINARY_ACTIVE,
            MemberModel::class,
        );
        $this->regulateBody(
            $manager,
            $founding,
            2,
            $body,
            $chair,
        );

        // A member with a function in a body is one of its members as well, and is installed as a member first.
        $this->installInBody(
            $manager,
            $founding,
            3,
            $body,
            $chair,
            InstallationFunctions::Member,
            InstallationFunctions::Chair,
        );

        $this->installInBody(
            $manager,
            $founding,
            4,
            $body,
            $this->getReference(
                MemberFixture::REF_MEMBER_ATTN_EXTERNAL_ACTIVE,
                MemberModel::class,
            ),
            InstallationFunctions::Member,
        );

        // Installed on founding, discharged ten days ago. Their membership had already expired thirty days ago, so at
        // the end of it they were still active, but activity is read as of today, which files them as non-active.
        $misclassified = $this->installInBody(
            $manager,
            $founding,
            5,
            $body,
            $this->getReference(
                MemberFixture::REF_MEMBER_ATTN_MISCLASSIFIED,
                MemberModel::class,
            ),
            InstallationFunctions::Member,
        );
        $this->dischargeFromBody(
            $manager,
            $discharge,
            1,
            $misclassified,
        );
    }

    /**
     * A fraternity, which is the only kind of body that has inactive members: it keeps members who no longer study
     * (HR art. 13), and they then have no function. It needs a chair and three active members, and an inactive one
     * does not count towards that, so three are installed alongside the graduate.
     */
    private function loadFraternity(
        ObjectManager $manager,
        Meeting $founding,
    ): void {
        $body = $this->foundBody(
            $manager,
            $founding,
            1,
            'DIS',
            'Dispuut Testgezelschap',
            BodyTypes::Fraternity,
        );
        $this->addReference(
            self::REF_BODY_FRATERNITY,
            $body,
        );

        $chair = $this->getReference(
            MemberFixture::REF_MEMBER_ATTN_ORDINARY_ACTIVE,
            MemberModel::class,
        );
        $this->regulateBody(
            $manager,
            $founding,
            2,
            $body,
            $chair,
        );

        $this->installInBody(
            $manager,
            $founding,
            3,
            $body,
            $chair,
            InstallationFunctions::Member,
            InstallationFunctions::Chair,
        );

        $this->installInBody(
            $manager,
            $founding,
            4,
            $body,
            $this->getReference(
                MemberFixture::REF_MEMBER_ATTN_EXTERNAL_ACTIVE,
                MemberModel::class,
            ),
            InstallationFunctions::Member,
        );

        // A member from outside the attention matrix, so that making them an active body member does not change what
        // any of those members are there to demonstrate.
        $this->installInBody(
            $manager,
            $founding,
            5,
            $body,
            $this->getReference(
                MemberFixture::REF_MEMBER_STUDENT,
                MemberModel::class,
            ),
            InstallationFunctions::Member,
        );

        // The graduate the "requiring attention" overview shows, because the finder counts an inactive body member
        // as active. This is the installation that has to be in a fraternity: in a committee the checker rejects it,
        // and rightly, because committees discharge members who are no longer part of them.
        $this->installInBody(
            $manager,
            $founding,
            6,
            $body,
            $this->getReference(
                MemberFixture::REF_MEMBER_ATTN_GRADUATE_ACTIVE,
                MemberModel::class,
            ),
            InstallationFunctions::InactiveMember,
        );
    }

    private function foundBody(
        ObjectManager $manager,
        Meeting $meeting,
        int $point,
        string $abbreviation,
        string $name,
        BodyTypes $type,
    ): Foundation {
        $decision = new Decision();
        $decision->setMeeting($meeting);
        $decision->point = $point;
        $decision->number = 1;

        $body = new Foundation();
        $body->abbr = $abbreviation;
        $body->name = $name;
        $body->bodyType = $type;
        $body->sequence = 1;
        $body->setDecision($decision);
        $decision->addSubdecision($body);

        $manager->persist($decision);
        $manager->persist($body);

        return $body;
    }

    /**
     * Approve the regulations of a body, authored by its chair.
     */
    private function regulateBody(
        ObjectManager $manager,
        Meeting $meeting,
        int $point,
        Foundation $body,
        MemberModel $chair,
    ): void {
        $decision = new Decision();
        $decision->setMeeting($meeting);
        $decision->point = $point;
        $decision->number = 1;

        $regulation = new BodyRegulation();
        $regulation->abbr = $body->abbr;
        $regulation->bodyType = $body->bodyType;
        $regulation->version = '1.0';
        $regulation->date = $meeting->date;
        $regulation->approval = true;
        $regulation->changes = false;
        $regulation->setMember($chair);
        $regulation->sequence = 1;
        $regulation->setDecision($decision);
        $decision->addSubdecision($regulation);

        $manager->persist($decision);
        $manager->persist($regulation);
    }

    /**
     * Install a member in a body through a decision of its own.
     *
     * A member who has a function is a member of the body as well, so more than one function may be given; they are
     * recorded in the order given, which is why "Lid" always comes first.
     *
     * @return Installation the installation for the first of the given functions
     */
    private function installInBody(
        ObjectManager $manager,
        Meeting $meeting,
        int $point,
        Foundation $body,
        MemberModel $member,
        InstallationFunctions ...$functions,
    ): Installation {
        $decision = new Decision();
        $decision->setMeeting($meeting);
        $decision->point = $point;
        $decision->number = 1;
        $manager->persist($decision);

        $installations = [];
        $sequence = 1;

        foreach ($functions as $function) {
            $installation = new Installation();
            $installation->foundation = $body;
            $installation->setMember($member);
            $installation->function = $function;
            $installation->sequence = $sequence++;
            $installation->setDecision($decision);
            $decision->addSubdecision($installation);

            $manager->persist($installation);

            $installations[] = $installation;
        }

        return $installations[0];
    }

    private function dischargeFromBody(
        ObjectManager $manager,
        Meeting $meeting,
        int $point,
        Installation $installation,
    ): void {
        $decision = new Decision();
        $decision->setMeeting($meeting);
        $decision->point = $point;
        $decision->number = 1;

        $discharge = new Discharge();
        $discharge->installation = $installation;
        $discharge->sequence = 1;
        $discharge->setDecision($decision);
        $decision->addSubdecision($discharge);

        $manager->persist($decision);
        $manager->persist($discharge);
    }

    /**
     * @return array<class-string<FixtureInterface>>
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            MemberFixture::class,
            MeetingFixture::class,
        ];
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['register'];
    }
}
