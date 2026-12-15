<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Association\Keyholder;
use App\Entity\Association\SubDecision;
use App\Entity\Association\SubDecision\Abrogation;
use App\Entity\Association\SubDecision\Annulment;
use App\Entity\Association\SubDecision\Board\Discharge as BoardDischarge;
use App\Entity\Association\SubDecision\Board\Installation as BoardInstallation;
use App\Entity\Association\SubDecision\Board\Release as BoardRelease;
use App\Entity\Association\SubDecision\Discharge;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Association\SubDecision\FoundationReference;
use App\Entity\Association\SubDecision\Installation;
use App\Entity\Association\SubDecision\Key\Granting as KeyGranting;
use App\Entity\Association\SubDecision\Key\Withdrawal as KeyWithdrawal;
use App\Entity\Association\SubDecision\Reappointment;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function assert;

class SubDecisionService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
        private readonly BoardService $boardService,
        private readonly KeyholderService $keyholderService,
        private readonly BodyService $bodyService,
    ) {
    }

    /**
     * Generates related entities of a subdecision into the projection.
     */
    public function generateRelated(SubDecision $subDecision): void
    {
        switch (true) {
            // Board-related
            case $subDecision instanceof BoardInstallation:
                $this->boardService->generateInstallation($subDecision);
                break;

            case $subDecision instanceof BoardRelease:
                $this->boardService->generateRelease($subDecision);
                break;

            case $subDecision instanceof BoardDischarge:
                $this->boardService->generateDischarge($subDecision);
                break;

            // Keyholder-related
            case $subDecision instanceof KeyGranting:
                $this->keyholderService->generateGranting($subDecision);
                break;

            case $subDecision instanceof KeyWithdrawal:
                $this->keyholderService->generateWithdrawal($subDecision);
                break;

            // Body-related
            case $subDecision instanceof Foundation:
                $this->bodyService->generateFoundation($subDecision);
                break;

            case $subDecision instanceof Abrogation:
                $this->bodyService->generateAbrogation($subDecision);
                break;

            case $subDecision instanceof Installation:
                $this->bodyService->generateInstallation($subDecision);
                break;

            case $subDecision instanceof Discharge:
                $this->bodyService->generateDischarge($subDecision);
                break;
        }

        $this->emWeb->persist($subDecision);
    }

    /**
     * Reverts the related entities of a subdecision in the projection, i.e. undoes {@see self::generateRelated()}.
     *
     * The subdecision itself is left alone: it remains part of the historical record, it is its decision that is
     * marked as annulled. Only the entities that were derived from it are removed or reset.
     *
     * Whether reverting is allowed at all is decided in the `Register` domain, which owns the register; by the time a
     * subdecision gets here it may be reverted. Reverting is however tolerant of missing related entities:
     * during a full (re)generation the decisions are processed before the body, board, and keyholder tables are
     * built, so there may be nothing to revert yet.
     */
    public function revertRelated(SubDecision $subDecision): void
    {
        switch (true) {
            // Board-related
            case $subDecision instanceof BoardInstallation:
                $boardMember = $this->findBoardMember($subDecision);
                $subDecision->clearBoardMember();

                if (null !== $boardMember) {
                    $this->emWeb->remove($boardMember);
                }

                break;

            case $subDecision instanceof BoardRelease:
                if ($this->stillReferences($subDecision)) {
                    $released = $this->findBoardMember($subDecision->installation);

                    if (null !== $released) {
                        $released->releaseDate = null;
                    }
                }

                break;

            case $subDecision instanceof BoardDischarge:
                if ($this->stillReferences($subDecision)) {
                    $discharged = $this->findBoardMember($subDecision->installation);

                    if (null !== $discharged) {
                        $discharged->dischargeDate = null;
                    }
                }

                break;

            // Keyholder-related
            case $subDecision instanceof KeyGranting:
                $keyholder = $this->findKeyholder($subDecision);
                $subDecision->clearKeyholder();

                if (null !== $keyholder) {
                    $this->emWeb->remove($keyholder);
                }

                break;

            case $subDecision instanceof KeyWithdrawal:
                if ($this->stillReferences($subDecision)) {
                    $withdrawn = $this->findKeyholder($subDecision->granting);

                    if (null !== $withdrawn) {
                        $withdrawn->withdrawnDate = null;
                    }
                }

                break;

            // Body-related
            case $subDecision instanceof Foundation:
                $body = $this->findBody($subDecision);
                $subDecision->clearBody();

                if (null !== $body) {
                    $this->emWeb->remove($body);
                }

                break;

            case $subDecision instanceof Abrogation:
                $body = $this->findFoundedBody($subDecision);
                $body?->removeSubdecision($subDecision);

                if (null !== $body) {
                    // Abolishing the body discharged the members still in it, so those discharges go as well.
                    foreach ($body->getMembers() as $bodyMember) {
                        $discharge = $bodyMember->installation->discharge;
                        $bodyMember->dischargeDate = $discharge?->decision->meeting->date;
                    }

                    $body->abrogationDate = null;
                }

                break;

            case $subDecision instanceof Installation:
                $bodyMember = $this->findBodyMember($subDecision);
                $body = $this->findFoundedBody($subDecision);
                $body?->removeSubdecision($subDecision);
                $subDecision->clearBodyMember();

                if (null !== $bodyMember) {
                    $body?->getMembers()->removeElement($bodyMember);
                    $this->emWeb->remove($bodyMember);
                }

                break;

            case $subDecision instanceof Discharge:
                if (!$this->stillReferences($subDecision)) {
                    break;
                }

                $installation = $subDecision->installation;
                $body = $this->findFoundedBody($installation);
                $body?->removeSubdecision($subDecision);

                // An abolished body discharges the members left in it, so that date must survive the revert.
                $bodyMember = $this->findBodyMember($installation);

                if (null !== $bodyMember) {
                    $bodyMember->dischargeDate = $body?->abrogationDate;
                }

                break;

            case $subDecision instanceof Reappointment:
                // Reappointments do not produce related entities, they only extend an installation.
                if ($this->stillReferences($subDecision)) {
                    $subDecision->installation->removeReappointment($subDecision);
                }

                break;
        }
    }

    /**
     * Whether the subdecision still has the subdecision, or decision, that it points at.
     *
     * A subdecision that turned out to be wrong is put right by replacing it with one of another kind, and the
     * projection can be left with the old one without what it pointed at. Doctrine leaves a typed property without a
     * default uninitialised when the columns behind it are empty, so such a property cannot be read directly. A
     * subdecision that points at nothing to begin with has nothing to be missing, and so always returns true.
     */
    public function stillReferences(SubDecision $subDecision): bool
    {
        [
            $declaringClass, $property
        ] = match (true) {
            $subDecision instanceof BoardRelease => [
                BoardRelease::class,
                'installation',
            ],
            $subDecision instanceof BoardDischarge => [
                BoardDischarge::class,
                'installation',
            ],
            $subDecision instanceof KeyWithdrawal => [
                KeyWithdrawal::class,
                'granting',
            ],
            $subDecision instanceof Discharge => [
                Discharge::class,
                'installation',
            ],
            $subDecision instanceof Reappointment => [
                Reappointment::class,
                'installation',
            ],
            $subDecision instanceof Annulment => [
                Annulment::class,
                'target',
            ],
            // Both installations and abrogations point back at the foundation of the body they are about.
            $subDecision instanceof FoundationReference => [
                FoundationReference::class,
                'foundation',
            ],
            default => [
                null,
                null,
            ],
        };

        if (null === $declaringClass) {
            return true;
        }

        return new ReflectionProperty($declaringClass, $property)->isInitialized($subDecision);
    }

    /**
     * Take the subdecision out of every body that lists it among the decisions it was shaped by.
     *
     * Reverting already does that for the body a subdecision was about, but a subdecision that is about to be deleted
     * has to be removed from any body at all, including one it can no longer point back to.
     */
    public function detachFromBodies(SubDecision $subDecision): void
    {
        // A subdecision is identified by the decision it belongs to and its place in it, and a composite identity
        // like that cannot be passed to a query as one value, so it goes in field by field.
        $bodies = $this->emWeb->getRepository(Body::class)
            ->createQueryBuilder('o')
            ->innerJoin(
                'o.subdecisions',
                's',
            )
            ->where('s.meeting_type = :meetingType')
            ->andWhere('s.meeting_number = :meetingNumber')
            ->andWhere('s.decision_point = :decisionPoint')
            ->andWhere('s.decision_number = :decisionNumber')
            ->andWhere('s.sequence = :sequence')
            ->setParameter(
                'meetingType',
                $subDecision->getMeetingType(),
            )
            ->setParameter(
                'meetingNumber',
                $subDecision->getMeetingNumber(),
            )
            ->setParameter(
                'decisionPoint',
                $subDecision->getDecisionPoint(),
            )
            ->setParameter(
                'decisionNumber',
                $subDecision->getDecisionNumber(),
            )
            ->setParameter(
                'sequence',
                $subDecision->sequence,
            )
            ->getQuery()
            ->getResult();

        foreach ($bodies as $body) {
            assert($body instanceof Body);
            $body->removeSubdecision($subDecision);
        }
    }

    /**
     * Find the body that the subdecision's foundation brought into being, if it still has one.
     */
    private function findFoundedBody(FoundationReference $subDecision): ?Body
    {
        if (!$this->stillReferences($subDecision)) {
            return null;
        }

        return $this->findBody($subDecision->foundation);
    }

    private function findBody(Foundation $foundation): ?Body
    {
        return $this->emWeb->getRepository(Body::class)
            ->findOneBy(['foundation' => $foundation]);
    }

    private function findBodyMember(Installation $installation): ?BodyMember
    {
        return $this->emWeb->getRepository(BodyMember::class)
            ->findOneBy(['installation' => $installation]);
    }

    private function findBoardMember(BoardInstallation $installation): ?BoardMember
    {
        return $this->emWeb->getRepository(BoardMember::class)
            ->findOneBy(['installationDec' => $installation]);
    }

    private function findKeyholder(KeyGranting $granting): ?Keyholder
    {
        return $this->emWeb->getRepository(Keyholder::class)
            ->findOneBy(['grantingDec' => $granting]);
    }
}
