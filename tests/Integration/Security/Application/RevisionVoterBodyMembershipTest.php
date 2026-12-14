<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security\Application;

use App\Entity\Activity\ActivityRevision;
use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\User\User;
use App\Security\Application\RevisionVoter;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function sprintf;

/**
 * {@see RevisionVoter} grants edit/view rights to the members of the body organising a revision, resolved from the
 * member's live body installations against the WORKING revision's body. The unit test pins the decision matrix with
 * stubs; this proves the real wiring against the seed: a member of the organising body may see and (while it is a
 * Draft) edit the revision, a member of a different body may not, and only a Draft is editable.
 *
 * The authenticated members have plain `ROLE_USER` (no board), so the reviewer short-circuit never fires and the
 * decision rests purely on ownership.
 */
final class RevisionVoterBodyMembershipTest extends DatabaseTestCase
{
    public function testAnBodyMemberMayViewTheirBodiesRevision(): void
    {
        // 8005 is installed in GETÉST but neither created nor authored the Hackathon; only body membership reaches it.
        $revision = $this->revisionForBody(
            'GETÉST',
            RevisionStatus::InReview,
        );
        $this->authenticate(8005);

        self::assertTrue(self::getContainer()->get('security.authorization_checker')->isGranted(
            RevisionVoter::VIEW,
            $revision,
        ));
    }

    public function testAMemberOfAnotherBodyMayNotViewTheRevision(): void
    {
        // 8027 is installed in KEUR, not GETÉST, and is neither creator nor author, so the body scope does not reach
        // them: body access is specific, not "any body I am in".
        $revision = $this->revisionForBody(
            'GETÉST',
            RevisionStatus::InReview,
        );
        $this->authenticate(8027);

        self::assertFalse(self::getContainer()->get('security.authorization_checker')->isGranted(
            RevisionVoter::VIEW,
            $revision,
        ));
    }

    public function testAnBodyMemberMayEditADraftButNotARevisionThatHasLeftDraft(): void
    {
        $this->authenticate(8005);

        // A Draft is editable in place by its body ...
        self::assertTrue(self::getContainer()->get('security.authorization_checker')->isGranted(
            RevisionVoter::EDIT,
            $this->revisionForBody(
                'GETÉST',
                RevisionStatus::Draft,
            ),
        ));
        // ... but an in-review revision is immutable (it must be revised through a freshly spawned draft instead), even
        // for the body.
        self::assertFalse(self::getContainer()->get('security.authorization_checker')->isGranted(
            RevisionVoter::EDIT,
            $this->revisionForBody(
                'GETÉST',
                RevisionStatus::InReview,
            ),
        ));
    }

    private function authenticate(int $lidnr): void
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
            sprintf(
                'The seed is expected to contain a user for member %d.',
                $lidnr,
            ),
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_USER'],
        ));
    }

    /**
     * The working revision of the activity organised by the given body and in the given state.
     */
    private function revisionForBody(
        string $abbr,
        RevisionStatus $status,
    ): ActivityRevision {
        $revision = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(
                ActivityRevision::class,
                'r',
            )
            ->join(
                'r.activity',
                'a',
            )
            ->join(
                'r.body',
                'o',
            )
            ->where('o.abbr = :abbr')
            ->andWhere('r.status = :status')
            ->andWhere('a.currentRevision = r')
            ->setParameter(
                'abbr',
                $abbr,
            )
            ->setParameter(
                'status',
                $status->value,
            )
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(
            ActivityRevision::class,
            $revision,
            sprintf(
                'The seed is expected to contain a %s revision organised by %s.',
                $status->value,
                $abbr,
            ),
        );

        return $revision;
    }
}
