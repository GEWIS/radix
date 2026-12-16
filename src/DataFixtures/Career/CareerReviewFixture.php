<?php

declare(strict_types=1);

namespace App\DataFixtures\Career;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Career\CareerLocalisedText;
use App\Entity\Career\Company;
use App\Entity\Career\CompanyRevision;
use App\Entity\Career\CompanyRevisionComment;
use App\Entity\Career\Vacancy;
use App\Entity\Career\VacancyRevision;
use App\Entity\Career\VacancyRevisionComment;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

use function assert;

/**
 * Puts the career review surfaces in every state a reviewer has to look at, so the approval queue, the status pages
 * and the timeline all have something to show without anybody having to click a company through the workflow by hand.
 *
 * Statuses are set directly rather than driven through the state machine: the guards require an authenticated
 * reviewer, which a fixture has no business creating, and what these seed is the resulting state rather than the
 * route to it.
 */
class CareerReviewFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    /** The slogan Orbit Analytics submitted. */
    private const string SUBMITTED_SLOGAN = 'Turning data into decisions, faster';

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $orbit = $this->getReference(
            'career-company-orbit-analytics',
            Company::class,
        );
        $delta = $this->getReference(
            'career-company-delta-robotics',
            Company::class,
        );
        $author = $this->getReference(
            'user-8004',
            User::class,
        );
        $reviewer = $this->getReference(
            'user-8003',
            User::class,
        );

        $this->submitProfile(
            $manager,
            $orbit,
            $author,
        );
        $this->rejectProfile(
            $manager,
            $delta,
            $author,
            $reviewer,
        );
        $this->requestChangesOnAVacancy(
            $manager,
            $author,
            $reviewer,
        );
        $this->leaveAProfileInDraft(
            $manager,
            $this->getReference(
                'career-company-halcyon-mobility',
                Company::class,
            ),
            $author,
        );

        $manager->flush();
    }

    /**
     * A profile still being written. Only a draft is editable, so without one neither the editor nor its edit lock
     * can be reached.
     */
    private function leaveAProfileInDraft(
        ObjectManager $manager,
        Company $company,
        User $author,
    ): void {
        $draft = $this->nextProfileDraft($company);
        $draft->setStatus(RevisionStatus::Draft);
        $draft->setAuthor($author->member);

        $manager->persist($draft);
    }

    /**
     * A profile waiting for the committee: the queue's happy path.
     */
    private function submitProfile(
        ObjectManager $manager,
        Company $company,
        User $author,
    ): void {
        $draft = $this->nextProfileDraft($company);
        $draft->setStatus(RevisionStatus::Submitted);
        $draft->setSubmittedAt(new DateTimeImmutable('-2 days'));
        $draft->setAuthor($author->member);
        $draft->slogan = new CareerLocalisedText(
            self::SUBMITTED_SLOGAN,
            'Sneller van data naar beslissingen',
        );

        $manager->persist($draft);
    }

    /**
     * A profile the committee turned down, with the reason still attached, so a rejected chain has something to read.
     */
    private function rejectProfile(
        ObjectManager $manager,
        Company $company,
        User $author,
        User $reviewer,
    ): void {
        $draft = $this->nextProfileDraft($company);
        $draft->setStatus(RevisionStatus::Rejected);
        $draft->setAuthor($author->member);
        $draft->setReviewer($reviewer->member);
        $draft->setReviewedAt(new DateTimeImmutable('-3 days'));
        $draft->description = new CareerLocalisedText(
            'Delta Robotics builds cobots. Contact us at info@example.com for a quote.',
            'Delta Robotics bouwt cobots. Neem contact op via info@example.com voor een offerte.',
        );

        $comment = new CompanyRevisionComment();
        $comment->setRevision($draft);
        $comment->author = $reviewer;
        $comment->body = 'The description reads as an advertisement rather than as a profile. Please tell our '
            . 'members what it is like to work with you instead.';

        $manager->persist($draft);
        $manager->persist($comment);
    }

    /**
     * The most involved case: a vacancy that came back with changes requested, the next draft already spawned, and the
     * conversation between the two still readable.
     */
    private function requestChangesOnAVacancy(
        ObjectManager $manager,
        User $author,
        User $reviewer,
    ): void {
        $vacancy = $this->getReference(
            'career-vacancy-controls-engineer',
            Vacancy::class,
        );
        $live = $vacancy->getLiveRevision();
        if (null === $live) {
            return;
        }

        $reviewed = $this->cloneVacancyRevision(
            $vacancy,
            $live,
        );
        $reviewed->setStatus(RevisionStatus::ChangesRequested);
        $reviewed->setAuthor($author->member);
        $reviewed->setReviewer($reviewer->member);
        $reviewed->setReviewedAt(new DateTimeImmutable('-5 days'));

        $feedback = new VacancyRevisionComment();
        $feedback->setRevision($reviewed);
        $feedback->author = $reviewer;
        $feedback->body = 'Could you say something about the salary range? Our members ask us about it every year.';

        $next = $this->cloneVacancyRevision(
            $vacancy,
            $reviewed,
        );
        $next->setStatus(RevisionStatus::Draft);
        $next->setAuthor($author->member);
        $vacancy->setCurrentRevision($next);

        $reply = new VacancyRevisionComment();
        $reply->setRevision($next);
        $reply->author = $author;
        $reply->body = 'Added the range to the description. Let us know if it needs to be more specific.';

        $manager->persist($reviewed);
        $manager->persist($feedback);
        $manager->persist($next);
        $manager->persist($reply);
    }

    /**
     * A fresh draft on top of the company's working head, linked into the chain and made the working head itself.
     */
    private function nextProfileDraft(Company $company): CompanyRevision
    {
        $source = $company->getCurrentRevision();
        assert($source instanceof CompanyRevision);

        $draft = new CompanyRevision();
        $draft->setRevisionNumber($source->getRevisionNumber() + 1);
        $draft->setPreviousRevision($source);
        $draft->slogan = $source->slogan->copy();
        $draft->website = $source->website->copy();
        $draft->description = $source->description->copy();
        $draft->squareLogo = $source->squareLogo;
        $draft->bannerLogo = $source->bannerLogo;
        $draft->contactName = $source->contactName;
        $draft->contactEmail = $source->contactEmail;
        $draft->contactPhone = $source->contactPhone;
        $draft->contactAddress = $source->contactAddress;

        $company->addRevision($draft);
        $company->setCurrentRevision($draft);

        return $draft;
    }

    private function cloneVacancyRevision(
        Vacancy $vacancy,
        VacancyRevision $source,
    ): VacancyRevision {
        $draft = new VacancyRevision();
        $draft->setRevisionNumber($source->getRevisionNumber() + 1);
        $draft->setPreviousRevision($source);
        $draft->name = $source->name->copy();
        $draft->location = $source->location->copy();
        $draft->website = $source->website->copy();
        $draft->description = $source->description->copy();
        $draft->attachment = $source->attachment->copy();
        $draft->contactName = $source->contactName;
        $draft->contactPhone = $source->contactPhone;
        $draft->contactEmail = $source->contactEmail;
        $draft->category = $source->category;
        $draft->startDate = $source->startDate;
        $draft->endDate = $source->endDate;
        $draft->addLabels($source->getLabels()->toArray());

        $vacancy->addRevision($draft);

        return $draft;
    }

    /**
     * @return array<array-key, class-string<Fixture>>
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            CompanyFixture::class,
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
