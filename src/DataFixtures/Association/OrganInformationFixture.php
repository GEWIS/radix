<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Application\Enums\SocialPlatform;
use App\Entity\Association\DecisionLocalisedText;
use App\Entity\Association\Member as MemberModel;
use App\Entity\Association\Organ;
use App\Entity\Association\OrganInformation;
use App\Entity\Association\OrganInformationRevision;
use App\Entity\Association\OrganLabel;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;
use Symfony\Component\String\Slugger\SluggerInterface;

use function strtolower;

/**
 * Gives the seeded bodies a page the website can show, so the overviews, the body pages and the cards have real text
 * and real images rather than an empty state everywhere.
 *
 * Statuses are set directly rather than driven through the state machine: the guards require an authenticated
 * reviewer, which a fixture has no business creating, and what this seeds is the resulting state rather than the
 * route to it.
 */
class OrganInformationFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public function __construct(
        private readonly OrganImageGenerator $imageGenerator,
        private readonly SluggerInterface $slugger,
    ) {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $reviewer = $this->getReference(
            'member-8000',
            MemberModel::class,
        );

        $this->createPage(
            $manager,
            $this->getReference(
                'organ-getest',
                Organ::class,
            ),
            $reviewer,
            shortDescriptionEn: 'The committee that tests everything nobody else wants to.',
            shortDescriptionNl: 'De commissie die test wat niemand anders wil testen.',
            descriptionEn: "## What we do\n\n"
                . 'GETÉST goes through every corner of the association that somebody else built and checks that it '
                . "still works. Expect thoroughness, opinions and a great deal of coffee.\n\n"
                . "We meet every other week, and we are always looking for members who enjoy breaking things.\n",
            descriptionNl: "## Wat we doen\n\n"
                . 'GETÉST loopt elke hoek van de vereniging na die iemand anders heeft gebouwd en controleert of het '
                . "nog werkt. Verwacht grondigheid, meningen en heel veel koffie.\n\n"
                . "We vergaderen elke twee weken en zoeken altijd leden die graag dingen slopen.\n",
            website: 'https://getest.gewis.nl',
            social: [
                SocialPlatform::Instagram->value => 'getest',
                SocialPlatform::Mastodon->value => 'getest@mastodon.social',
            ],
        );

        $this->createPage(
            $manager,
            $this->getReference(
                'organ-keur',
                Organ::class,
            ),
            $reviewer,
            shortDescriptionEn: 'Three members who decide what is good enough.',
            shortDescriptionNl: 'Drie leden die bepalen wat goed genoeg is.',
            descriptionEn: 'KEUR looks at what the association produces and says whether it passes. We publish our '
                . 'findings after every round.',
            descriptionNl: 'KEUR bekijkt wat de vereniging maakt en zegt of het door de keuring komt. Na elke ronde '
                . 'publiceren we onze bevindingen.',
            website: null,
            social: [SocialPlatform::Discord->value => 'keurKEUR1'],
        );

        // The party committee: its page has the Fun label, so the committee page has a label to show. The other
        // pages have none, which is what a committee that has not picked labels looks like.
        $this->createPage(
            $manager,
            $this->getReference(
                'organ-bac',
                Organ::class,
            ),
            $reviewer,
            shortDescriptionEn: 'The committee that turns a study association into a party.',
            shortDescriptionNl: 'De commissie die van een studievereniging een feest maakt.',
            descriptionEn: 'BAC plans the parties the rest of the year is built around: the study week, the '
                . "association's birthday and everything in between.\n\n"
                . 'If you enjoy a good party and want to help make one, come and find us.',
            descriptionNl: 'BAC plant de feesten waar de rest van het jaar omheen draait: de studieweek, het '
                . "verenigingsjaarfeest en alles daartussen.\n\n"
                . 'Als jij van een goed feestje houdt en mee wilt helpen het te maken, kom dan langs.',
            website: null,
            social: [SocialPlatform::Instagram->value => 'bac.gewis'],
            labels: [
                $this->getReference(
                    OrganLabelFixture::REFERENCE_FUN,
                    OrganLabel::class,
                ),
            ],
        );

        // A third page left at its approved revision, so one page still has its current revision equal to its live
        // revision once BodyReviewFixture adds a draft to another.
        $this->createPage(
            $manager,
            $this->getReference(
                'organ-kcc',
                Organ::class,
            ),
            $reviewer,
            shortDescriptionEn: 'The committee that keeps the coffee coming.',
            shortDescriptionNl: 'De commissie die zorgt dat de koffie blijft komen.',
            descriptionEn: 'KCC keeps the machines running and the beans in stock, and will tell anybody who asks '
                . 'far more about roasting than they wanted to know.',
            descriptionNl: 'KCC houdt de machines draaiend en de bonen op voorraad, en vertelt iedereen die het '
                . 'vraagt veel meer over branden dan ze wilden weten.',
            website: null,
            social: [],
        );

        $manager->flush();
    }

    /**
     * @param array<string, string> $social
     * @param OrganLabel[]          $labels
     */
    private function createPage(
        ObjectManager $manager,
        Organ $organ,
        MemberModel $reviewer,
        string $shortDescriptionEn,
        string $shortDescriptionNl,
        string $descriptionEn,
        string $descriptionNl,
        ?string $website,
        array $social,
        array $labels = [],
    ): void {
        $abbr = $organ->abbr;

        $information = new OrganInformation();
        $information->organ = $organ;
        $organ->organInformation = $information;

        $revision = new OrganInformationRevision();
        $revision->setStatus(RevisionStatus::Approved);
        $revision->setRevisionNumber(1);
        $revision->setAuthor($reviewer);
        $revision->setReviewer($reviewer);
        $revision->shortDescription = new DecisionLocalisedText(
            $shortDescriptionEn,
            $shortDescriptionNl,
        );
        $revision->description = new DecisionLocalisedText(
            $descriptionEn,
            $descriptionNl,
        );
        // An abbreviation is a name, not an address: GETÉST has an accent that the validator rejects in a local
        // part, which would make the seeded page unsaveable until the field was edited by hand.
        $revision->email = $this->slugger->slug($abbr)->lower() . '@gewis.nl';
        $revision->website = $website;
        $revision->updateSocialLinks($social);
        $revision->addLabels($labels);

        // The fixture artwork is drawn at the shape it is shown in, so the whole of it is the crop.
        $cover = $this->imageGenerator->storeBanner($abbr);
        $revision->bannerSource = $cover;
        $revision->bannerPath = $cover;
        $revision->bannerCrop = $this->wholeFrame();

        $thumbnail = $this->imageGenerator->storeLogo($abbr);
        $revision->logoSource = $thumbnail;
        $revision->logoPath = $thumbnail;
        $revision->logoCrop = $this->wholeFrame();

        $information->addRevision($revision);
        $information->setCurrentRevision($revision);
        $information->setLiveRevision($revision);

        $manager->persist($information);
        $manager->persist($revision);

        $this->addReference(
            'organ-information-' . strtolower($abbr),
            $information,
        );
    }

    /**
     * @return array<string, float>
     */
    private function wholeFrame(): array
    {
        return [
            'x' => 0.0,
            'y' => 0.0,
            'width' => 1.0,
            'height' => 1.0,
        ];
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            ProjectionReferenceFixture::class,
            OrganLabelFixture::class,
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
