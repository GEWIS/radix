<?php

declare(strict_types=1);

namespace App\DataFixtures\Query;

use App\Entity\Association\SavedQuery;
use App\Entity\Register\Enums\AddressTypes;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Enums\Studies;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

use function sprintf;

/**
 * The stored queries the query console opens with, so it has something to run before anyone has written one.
 */
class SavedQueryFixture extends Fixture implements FixtureGroupInterface
{
    public const string REF_QUERY_UNDERAGE = 'query-underage';
    public const string REF_QUERY_MEMBER_DETAILS = 'query-member-details';
    public const string REF_QUERY_EXPIRING_STUDYING_MEMBERS = 'query-expiring-studying-members';

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $underage = new SavedQuery();
        $underage->category = 'BAC/BHV';
        $underage->name = 'Underage members (18-)';
        $underage->query = <<<'DQL'
            SELECT m FROM db:Member as m
            WHERE DATE_ADD(m.birth, 216, 'MONTH') > CURRENT_DATE() AND m.generation >= YEAR(CURRENT_DATE()) - 18
            ORDER BY m.birth
            DQL;
        $manager->persist($underage);
        $this->addReference(
            self::REF_QUERY_UNDERAGE,
            $underage,
        );

        // Used for attendance lists at a GMM, among other things.
        $details = new SavedQuery();
        $details->category = 'Secretary';
        $details->name = 'Get member details based on membership number';
        $details->query = sprintf(
            <<<'DQL'
            SELECT DISTINCT
                m.lidnr,
                m.email,
                m.birth,
                m.generation,
                (CASE
                    WHEN m.middleName IS NULL THEN CONCAT(m.firstName, ' ', m.lastName)
                    ELSE CONCAT(m.firstName, ' ', m.middleName, ' ', m.lastName)
                    END) AS name,
                a.street,
                a.number,
                a.postalCode,
                a.city,
                a.country,
                a.type,
                m.supremum
            FROM db:Member AS m
                INNER JOIN db:Address AS a ON a.member = m
                LEFT JOIN db:BodyMember AS o ON o.member = m
            WHERE (m.lidnr in (9006, 9093))
                        AND ((a.type = '%1$s' AND NOT EXISTS(SELECT mad
                                FROM db:Member as mad
                                LEFT JOIN mad.addresses AS ad
                                WHERE ad.type = '%2$s' AND mad.lidnr = m.lidnr))
                            OR (a.type = '%2$s' AND NOT EXISTS(SELECT mads
                                FROM db:Member as mads
                                LEFT JOIN mads.addresses AS ads
                                WHERE ads.type = '%3$s' AND mads.lidnr = m.lidnr))
                            OR (a.type = '%3$s'))
            ORDER BY m.lidnr ASC
            DQL,
            AddressTypes::Home->value,
            AddressTypes::Student->value,
            AddressTypes::Mail->value,
        );
        $manager->persist($details);
        $this->addReference(
            self::REF_QUERY_MEMBER_DETAILS,
            $details,
        );

        // Needed for renewal at the end of the year
        $details = new SavedQuery();
        $details->category = 'Secretary';
        $details->name = 'Get expiring studying members';
        $details->query = sprintf(
            <<<'DQL'
            SELECT DISTINCT
                -- Information to share with ESA for renewal verification:
                m.lidnr,
                m.studentNumber,
                (CASE
                    WHEN m.middleName IS NULL THEN CONCAT(m.firstName, ' ', m.lastName)
                    ELSE CONCAT(m.firstName, ' ', m.middleName, ' ', m.lastName)
                    END) AS name,
                -- For internal use only, no need to show this to ESA:
                m.type,
                m.expiration,
                m.generation
            FROM db:Member AS m
            WHERE DATE_SUB(m.expiration, 90, 'DAY') < CURRENT_DATE()
                AND DATE_ADD(m.expiration, 30, 'DAY') >= CURRENT_DATE()
                AND (m.type = '%1$s' OR m.type = '%2$s')
                AND m.study <> '%3$s'
                AND m.studentNumber <> ''
            ORDER BY m.generation, m.lidnr ASC
            DQL,
            MembershipTypes::Ordinary->value,
            MembershipTypes::External->value,
            Studies::None->value,
        );
        $manager->persist($details);
        $this->addReference(
            self::REF_QUERY_EXPIRING_STUDYING_MEMBERS,
            $details,
        );

        $manager->flush();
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
