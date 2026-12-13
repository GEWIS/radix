<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Application\Enums\SocialPlatform;
use App\Entity\Association\DecisionLocalisedText;
use App\Entity\Association\Member as MemberModel;
use App\Entity\Association\OrganInformation;
use App\Entity\Association\OrganInformationRevision;
use App\Entity\Association\OrganInformationRevisionComment;
use App\Entity\User\User;
use App\Service\Association\OrganInformationRevisionCloner;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

/**
 * Leaves one body waiting on the board, so the review queue and the review screen have something to show without
 * anybody having to click a page through the workflow by hand. The submitted revision changes text, drops a social link
 * and adds another, which is what makes the comparison worth looking at.
 *
 * Statuses are set directly rather than driven through the state machine, for the same reason
 * {@see OrganInformationFixture} does.
 */
class BodyReviewFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public function __construct(
        private readonly OrganImageGenerator $imageGenerator,
        private readonly OrganInformationRevisionCloner $cloner,
    ) {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $information = $this->getReference(
            'organ-information-keur',
            OrganInformation::class,
        );
        $live = $information->getLiveRevision();
        if (null === $live) {
            return;
        }

        $author = $this->getReference(
            'member-8001',
            MemberModel::class,
        );

        $draft = new OrganInformationRevision();
        $draft->setStatus(RevisionStatus::Submitted);
        $draft->setSubmittedAt(new DateTimeImmutable('-4 days'));
        $draft->setRevisionNumber(2);
        $draft->setPreviousRevision($live);
        $draft->setAuthor($author);
        $draft->shortDescription = new DecisionLocalisedText(
            'Three members who decide what is good enough, and say why.',
            'Drie leden die bepalen wat goed genoeg is, en uitleggen waarom.',
        );
        $draft->description = new DecisionLocalisedText(
            'KEUR looks at what the association produces and says whether it passes. We publish our findings after '
            . 'every round, together with the reasoning behind them.',
            'KEUR bekijkt wat de vereniging maakt en zegt of het door de keuring komt. Na elke ronde publiceren we '
            . 'onze bevindingen, samen met de onderbouwing.',
        );
        $draft->email = $live->email;
        $draft->website = 'https://keur.gewis.nl';
        $draft->bannerSource = $live->bannerSource;
        $draft->bannerCrop = $live->bannerCrop;
        $draft->bannerPath = $live->bannerPath;

        // A different card image, so the board has two of them to look at side by side.
        $thumbnail = $this->imageGenerator->storeLogo('KEUR 2');
        $draft->logoSource = $thumbnail;
        $draft->logoPath = $thumbnail;
        $draft->logoCrop = $live->logoCrop;

        // The invite code is gone and an Instagram account has appeared, which is the kind of change the section exists
        // to show.
        $draft->updateSocialLinks([SocialPlatform::Instagram->value => 'keurgewis']);

        $information->addRevision($draft);
        $information->setCurrentRevision($draft);

        $manager->persist($draft);

        $comment = new OrganInformationRevisionComment();
        $comment->attachTo($draft);
        $comment->author = $this->getReference(
            'user-8001',
            User::class,
        );
        $comment->body = 'We rewrote the description and moved from Discord to Instagram.';
        $manager->persist($comment);

        $this->leaveADraft(
            $manager,
            $author,
        );

        $manager->flush();
    }

    /**
     * A page still being written. Only a draft is editable, so without one neither the editor nor its edit lock can
     * be reached.
     */
    private function leaveADraft(
        ObjectManager $manager,
        MemberModel $author,
    ): void {
        $information = $this->getReference(
            'organ-information-getÉst',
            OrganInformation::class,
        );
        $live = $information->getLiveRevision();
        if (null === $live) {
            return;
        }

        // Through the cloner the application itself uses, so the seeded draft is the draft an editor would have
        // produced. Copying the fields here left the social links behind.
        $draft = $this->cloner->cloneAsDraft($live);
        $draft->setAuthor($author);

        $manager->persist($draft);
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            OrganInformationFixture::class,
            UserFixture::class,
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
