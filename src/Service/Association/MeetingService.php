<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\Enums\Languages;
use App\Entity\Association\Decision as ProjectionDecision;
use App\Entity\Association\Meeting as ProjectionMeeting;
use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Association\SubDecision as ProjectionSubDecision;
use App\Entity\Register\Decision as RegisterDecision;
use App\Entity\Register\Meeting as RegisterMeeting;
use App\Entity\Register\Member as RegisterMember;
use App\Entity\Register\SubDecision as RegisterSubDecision;
use App\Repository\Register\DecisionRepository;
use App\Repository\Register\MeetingRepository;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Proxy;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function array_reverse;
use function assert;
use function count;
use function get_parent_class;
use function implode;
use function is_a;
use function preg_replace;
use function sprintf;

class MeetingService
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly MeetingRepository $meetingRepository,
        private readonly DecisionRepository $decisionRepository,
        private readonly SubDecisionService $subDecisionService,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
        private readonly MailerInterface $mailer,
        private readonly string $mailToReportErrorAddress,
        private readonly string $mailToReportErrorName,
    ) {
    }

    /**
     * Find the projection's twin of a meeting, if it has already been projected.
     */
    private function findProjectedMeeting(RegisterMeeting $meeting): ?ProjectionMeeting
    {
        return $this->emWeb->getRepository(ProjectionMeeting::class)->find([
            'type' => $meeting->type,
            'number' => $meeting->getNumber(),
        ]);
    }

    /**
     * Find the projection's twin of a decision, if it has already been projected.
     */
    private function findProjectedDecision(RegisterDecision $decision): ?ProjectionDecision
    {
        return $this->emWeb->getRepository(ProjectionDecision::class)->find([
            'meeting_type' => $decision->meeting->type,
            'meeting_number' => $decision->meeting->getNumber(),
            'point' => $decision->point,
            'number' => $decision->number,
        ]);
    }

    /**
     * Find the projection's twin of the decision a subdecision belongs to.
     *
     * Keyed off the subdecision's own columns rather than off its decision, so that reaching the twin does not first
     * have to load the register's decision.
     */
    private function findProjectedDecisionOf(RegisterSubDecision $subdecision): ?ProjectionDecision
    {
        return $this->emWeb->getRepository(ProjectionDecision::class)->find([
            'meeting_type' => $subdecision->getMeetingType(),
            'meeting_number' => $subdecision->getMeetingNumber(),
            'point' => $subdecision->getDecisionPoint(),
            'number' => $subdecision->getDecisionNumber(),
        ]);
    }

    /**
     * Find the projection's twin of a subdecision, if it has already been projected.
     */
    private function findProjectedSubDecision(RegisterSubDecision $subdecision): ?ProjectionSubDecision
    {
        return $this->emWeb->getRepository(ProjectionSubDecision::class)->find([
            'meeting_type' => $subdecision->getMeetingType(),
            'meeting_number' => $subdecision->getMeetingNumber(),
            'decision_point' => $subdecision->getDecisionPoint(),
            'decision_number' => $subdecision->getDecisionNumber(),
            'sequence' => $subdecision->sequence,
        ]);
    }

    /**
     * Build the projection by replaying every meeting in the order they took place.
     *
     * The projection is a materialised view of the register, and the register is append-only: the state it describes is
     * what remains after going through the decisions in order. Every subdecision is applied the moment it is
     * reached, including the annulments, which revert what their target set in motion at exactly the point in the
     * register where that happened. Entities being created and later removed again along the way is expected, and is
     * what makes the result the same whether the projection was empty or already up to date.
     *
     * Progress is reported through the callback rather than written to the console here, so that the service stays
     * usable outside of a command.
     *
     * @param (Closure(int $current, int $total): void)|null $onProgress
     */
    public function generate(?Closure $onProgress = null): void
    {
        // every meeting, oldest first
        $meetings = $this->meetingRepository->findAllWithDecisionCount(true);
        $total = count($meetings);

        $num = 0;
        foreach ($meetings as $meeting) {
            // A projected meeting the replay reads back is served from the identity map while still
            // managed and re-queried after a clear, so a periodic flush costs nothing extra; keeping
            // everything managed makes each flush more expensive.
            if (0 === $num % 20) {
                $this->emWeb->flush();
                $this->emWeb->clear();
            }

            $this->generateMeeting($meeting[0]);
            ++$num;

            if (null === $onProgress) {
                continue;
            }

            $onProgress($num, $total);
        }

        // The linking pass reads projected decisions back by name, and an entity that is only
        // persisted is in neither the identity map nor the table, so the last batch has to
        // reach the database before it runs.
        $this->emWeb->flush();

        $this->linkCounterparts();

        $this->emWeb->flush();
    }

    /**
     * Link every projected decision that repeats another to the one it repeats.
     *
     * A pass of its own rather than part of projecting a decision, because the meetings are replayed oldest first and a
     * virtual meeting may sort before the meeting whose decision it repeats (a meeting's date can be corrected after
     * the fact). Projecting them in one go and matching up afterwards is what makes the link independent of that order.
     */
    private function linkCounterparts(): void
    {
        foreach ($this->decisionRepository->findRepeats() as $decision) {
            $projectionDecision = $this->findProjectedDecision($decision);
            $counterpart = $decision->counterpart;

            if (
                null === $projectionDecision
                || null === $counterpart
            ) {
                continue;
            }

            $projectionDecision->counterpart = $this->findProjectedDecision($counterpart);
        }
    }

    public function generateMeeting(RegisterMeeting $meeting): void
    {
        $projectionMeeting = $this->findProjectedMeeting($meeting);

        if (null === $projectionMeeting) {
            $projectionMeeting = new ProjectionMeeting();
            $projectionMeeting->type = $meeting->type;
            $projectionMeeting->number = $meeting->getNumber();
            $projectionMeeting->date = $meeting->date;
        } elseif ($projectionMeeting->date->format('Y-m-d') !== $meeting->date->format('Y-m-d')) {
            // The type and number identify the meeting and can therefore never change, but the date can be corrected
            // after the fact, so it must be kept in sync. Only assign it when the stored date actually differs:
            // Doctrine compares objects by identity, so assigning an equal but distinct DateTimeImmutable marks the
            // meeting as changed and rewrites the row on every projection.
            $projectionMeeting->date = $meeting->date;
        }

        foreach ($meeting->getDecisions() as $decision) {
            try {
                $this->generateDecision(
                    $decision,
                    $projectionMeeting,
                );
            } catch (Throwable $e) {
                $this->sendDecisionExceptionMail(
                    $e,
                    $decision,
                );
                continue;
            }
        }

        $this->emWeb->persist($projectionMeeting);
    }

    public function generateDecision(
        RegisterDecision $decision,
        ?ProjectionMeeting $projectionMeeting = null,
    ): void {
        if (null === $projectionMeeting) {
            $projectionMeeting = $this->findProjectedMeeting($decision->meeting);

            if (null === $projectionMeeting) {
                throw new LogicException('Decision without meeting');
            }
        }

        $projectionDecision = $this->findProjectedDecision($decision);

        if (null === $projectionDecision) {
            $projectionDecision = new ProjectionDecision();
            $projectionDecision->setMeeting($projectionMeeting);
            $projectionDecision->point = $decision->point;
            $projectionDecision->number = $decision->number;
        }

        // The decision a virtual one repeats, as far as it can be determined here: a decision the projection does not
        // know yet is left for {@see self::linkCounterparts()}, which runs once every meeting has been replayed.
        $counterpart = $decision->counterpart;
        $projectedCounterpart = null === $counterpart
            ? null
            : $this->findProjectedDecision($counterpart);

        if (
            null === $counterpart
            || null !== $projectedCounterpart
        ) {
            $projectionDecision->counterpart = $projectedCounterpart;
        }

        $contentNL = [];
        $contentEN = [];

        foreach ($decision->getSubdecisions() as $subdecision) {
            $projectionSubDecision = $this->generateSubDecision(
                $subdecision,
                $projectionDecision,
            );
            // Applied right here, so that what a subdecision brings about is in place before the next one is read.
            $this->subDecisionService->generateRelated($projectionSubDecision);
            $contentNL[] = $subdecision->getTranslatedContent(
                $this->translator,
                Languages::Dutch,
            );
            $contentEN[] = $subdecision->getTranslatedContent(
                $this->translator,
                Languages::English,
            );
        }

        $projectionDecision->contentNL = implode(
            ' ',
            $contentNL,
        );
        $projectionDecision->contentEN = implode(
            ' ',
            $contentEN,
        );

        $this->emWeb->persist($projectionDecision);
    }

    /**
     * A subdecision written after its decision was recorded leaves the decision itself with the text it had before, and
     * that text is what the site shows and what the search reads. A decision the projection does not know yet is left
     * to {@see self::generateDecision()}, which is about to write it in full.
     */
    public function refreshDecisionContent(RegisterDecision $decision): void
    {
        $projectionDecision = $this->findProjectedDecision($decision);

        if (null === $projectionDecision) {
            return;
        }

        $contentNL = [];
        $contentEN = [];

        foreach ($decision->getSubdecisions() as $subdecision) {
            $contentNL[] = $subdecision->getTranslatedContent(
                $this->translator,
                Languages::Dutch,
            );
            $contentEN[] = $subdecision->getTranslatedContent(
                $this->translator,
                Languages::English,
            );
        }

        $projectionDecision->contentNL = implode(
            ' ',
            $contentNL,
        );
        $projectionDecision->contentEN = implode(
            ' ',
            $contentEN,
        );

        $this->emWeb->persist($projectionDecision);
    }

    /**
     * Project a subdecision onto its `App\Entity\Association\SubDecision` counterpart.
     *
     * The two class trees mirror each other one-for-one, so which projected class belongs to a subdecision follows from
     * that subdecision's own class name.
     */
    public function generateSubDecision(
        RegisterSubDecision $subdecision,
        ?ProjectionDecision $projectionDecision = null,
    ): ProjectionSubDecision {
        if (null === $projectionDecision) {
            $projectionDecision = $this->findProjectedDecisionOf($subdecision);

            if (null === $projectionDecision) {
                throw new LogicException('Decision without meeting');
            }
        }

        // The projection's subdecision is the same class one namespace over, so the class to build is the register's
        // with `Register` swapped for `Association`. A subdecision whose name does not rewrite would silently build a
        // register entity here, which is a bug rather than a case to handle.
        /** @var class-string<ProjectionSubDecision> $class */
        $class = preg_replace(
            '/^App\\\\Entity\\\\Register\\\\/',
            'App\\\\Entity\\\\Association\\\\',
            $this->realClass($subdecision),
        );

        if (
            !is_a(
                $class,
                ProjectionSubDecision::class,
                true,
            )
        ) {
            throw new LogicException(sprintf('No projection exists for %s', $subdecision::class));
        }

        $projectionSubDecision = $this->findProjectedSubDecision($subdecision);

        if (
            null !== $projectionSubDecision
            && $this->realClass($projectionSubDecision) !== $class
        ) {
            // A subdecision that turned out to be wrong is put right by replacing it with one of another kind, and then
            // this position no longer matches what the projection has at it. Nothing about the old one is still true,
            // so it goes, along with everything derived from it, rather than being converted into the new one; keeping
            // it would leave the body member it discharged, or the body it founded, based on a decision that was never
            // taken. Its removal has to reach the database before the replacement takes its place, because they share
            // an identity and a single flush would insert before it deletes.
            $this->deleteSubDecision($projectionSubDecision);
            $this->emWeb->flush();

            $projectionSubDecision = null;
        }

        if (null === $projectionSubDecision) {
            $projectionSubDecision = new $class();
            $projectionSubDecision->setDecision($projectionDecision);
            $projectionSubDecision->sequence = $subdecision->sequence;
        }

        if ($subdecision instanceof RegisterSubDecision\FoundationReference) {
            // The report subdecision is the same class in the report namespace, built by rewriting the
            // namespace above; asserting it here is what lets the branch use that class's setters.
            assert($projectionSubDecision instanceof ProjectionSubDecision\FoundationReference);

            $ref = $subdecision->foundation;
            $foundation = $this->findProjectedSubDecision($ref);
            assert($foundation instanceof ProjectionSubDecision\Foundation);

            $projectionSubDecision->foundation = $foundation;
        }

        if ($subdecision instanceof RegisterSubDecision\Installation) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Installation);

            $projectionSubDecision->function = $subdecision->function;
            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
        } elseif (
            $subdecision instanceof RegisterSubDecision\Reappointment
            || $subdecision instanceof RegisterSubDecision\Discharge
        ) {
            assert(
                $projectionSubDecision instanceof ProjectionSubDecision\Reappointment
                || $projectionSubDecision instanceof ProjectionSubDecision\Discharge,
            );

            $ref = $subdecision->installation;
            $installation = $this->findProjectedSubDecision($ref);
            assert($installation instanceof ProjectionSubDecision\Installation);

            $projectionSubDecision->installation = $installation;
        } elseif ($subdecision instanceof RegisterSubDecision\Foundation) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Foundation);

            $projectionSubDecision->name = $subdecision->name;
            $projectionSubDecision->abbr = $subdecision->abbr;
            $projectionSubDecision->purpose = $subdecision->getPurpose();
            $projectionSubDecision->bodyType = $subdecision->bodyType;
        } elseif (
            $subdecision instanceof RegisterSubDecision\Financial\Statement
            || $subdecision instanceof RegisterSubDecision\Financial\Budget
            || $subdecision instanceof RegisterSubDecision\BodyRegulation
        ) {
            // Budgets and financial statements from the 147 board meetings before BV 1209 can have an "unknown"
            // author, so the member is allowed to be null here; the report then shows "unknown".
            assert(
                $projectionSubDecision instanceof ProjectionSubDecision\Financial\Budget
                || $projectionSubDecision instanceof ProjectionSubDecision\BodyRegulation,
            );

            if (null !== $subdecision->getMember()) {
                $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
            }

            if ($subdecision instanceof RegisterSubDecision\BodyRegulation) {
                assert($projectionSubDecision instanceof ProjectionSubDecision\BodyRegulation);

                $projectionSubDecision->abbr = $subdecision->abbr;
                $projectionSubDecision->setBodyType($subdecision->bodyType);
            } else {
                assert($projectionSubDecision instanceof ProjectionSubDecision\Financial\Budget);

                $projectionSubDecision->name = $subdecision->name;
            }

            $projectionSubDecision->version = $subdecision->version;
            $projectionSubDecision->date = $subdecision->date;
            $projectionSubDecision->approval = $subdecision->approval;
            $projectionSubDecision->changes = $subdecision->changes;
        } elseif ($subdecision instanceof RegisterSubDecision\Minutes) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Minutes);

            $meeting = $this->findProjectedMeeting($subdecision->getTarget());
            assert($meeting instanceof ProjectionMeeting);

            $projectionSubDecision->meeting = $meeting;
            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
            $projectionSubDecision->approval = $subdecision->approval;
            $projectionSubDecision->changes = $subdecision->changes;
        } elseif ($subdecision instanceof RegisterSubDecision\Board\Installation) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Board\Installation);

            $projectionSubDecision->function = $subdecision->function;
            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
            $projectionSubDecision->date = $subdecision->date;
        } elseif ($subdecision instanceof RegisterSubDecision\Board\Release) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Board\Release);

            $ref = $subdecision->installation;
            $installation = $this->findProjectedSubDecision($ref);
            assert($installation instanceof ProjectionSubDecision\Board\Installation);

            $projectionSubDecision->installation = $installation;
            $projectionSubDecision->date = $subdecision->date;
        } elseif ($subdecision instanceof RegisterSubDecision\Board\Discharge) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Board\Discharge);

            $ref = $subdecision->installation;
            $installation = $this->findProjectedSubDecision($ref);
            assert($installation instanceof ProjectionSubDecision\Board\Installation);

            $projectionSubDecision->installation = $installation;
        } elseif ($subdecision instanceof RegisterSubDecision\Board\Candidacy) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Board\Candidacy);

            $projectionSubDecision->boardYear = $subdecision->boardYear;
        } elseif ($subdecision instanceof RegisterSubDecision\Board\Candidate) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Board\Candidate);

            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
        } elseif ($subdecision instanceof RegisterSubDecision\Key\Granting) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Key\Granting);

            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
            $projectionSubDecision->until = $subdecision->until;
        } elseif ($subdecision instanceof RegisterSubDecision\Key\Withdrawal) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Key\Withdrawal);

            $ref = $subdecision->granting;
            $granting = $this->findProjectedSubDecision($ref);
            assert($granting instanceof ProjectionSubDecision\Key\Granting);

            $projectionSubDecision->granting = $granting;
            $projectionSubDecision->withdrawnOn = $subdecision->withdrawnOn;
        } elseif ($subdecision instanceof RegisterSubDecision\Member\Warning) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Member\Warning);

            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
        } elseif ($subdecision instanceof RegisterSubDecision\Member\Suspension) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Member\Suspension);

            $projectionSubDecision->setMember($this->findMember($subdecision->getMember()));
            $projectionSubDecision->since = $subdecision->since;
            $projectionSubDecision->until = $subdecision->until;
        } elseif ($subdecision instanceof RegisterSubDecision\Annulment) {
            assert($projectionSubDecision instanceof ProjectionSubDecision\Annulment);

            $target = $this->findProjectedDecision($subdecision->target);
            assert($target instanceof ProjectionDecision);

            $projectionSubDecision->target = $target;

            // Annulment must be handled here, because the subdecision is the annulment itself, not the target
            // subdecision(s).
            $this->annulDecision($target);
        }

        // Abolish decisions are handled by FoundationReference.
        // Other decisions don't need special handling.

        $projectionSubDecision->contentNL = $subdecision->getTranslatedContent(
            $this->translator,
            Languages::Dutch,
        );
        $projectionSubDecision->contentEN = $subdecision->getTranslatedContent(
            $this->translator,
            Languages::English,
        );
        $this->emWeb->persist($projectionSubDecision);

        return $projectionSubDecision;
    }

    /**
     * Annuls a previously recorded decision and its subdecisions in the projection.
     *
     * The effects of a target decision are reverted by undoing or removing the entities that were derived from its
     * subdecisions; each subdecision type is handled explicitly by {@see SubDecisionService::revertRelated()}.
     *
     * The register operates as a register, meaning the chronological order of decisions must be preserved. A target
     * decision made at point X may be annulled at point Z, but only while no decision in between builds on it. That
     * rule is enforced in the `Register` domain, which owns the register and rejects an annulment that breaks it; by
     * the time an annulment reaches the projection it merely has to be applied.
     *
     * The subdecisions are reverted in reverse order, adhering to the ordering assumption within the decision.
     */
    private function annulDecision(ProjectionDecision $target): void
    {
        foreach (array_reverse($target->getSubdecisions()->toArray()) as $targetSubDecision) {
            $this->subDecisionService->revertRelated($targetSubDecision);
        }
    }

    /**
     * Undoes an annulment, restoring the entities that were derived from the annulled decision.
     *
     * The same register assumption applies as for {@see self::annulDecision()}: the annulment can only be undone while
     * nothing has been decided about the affected entities since.
     */
    private function unannulDecision(ProjectionDecision $target): void
    {
        foreach ($target->getSubdecisions() as $targetSubDecision) {
            $this->subDecisionService->generateRelated($targetSubDecision);
        }
    }

    public function deleteDecision(RegisterDecision $decision): void
    {
        $projectionDecision = $this->findProjectedDecision($decision);

        foreach (array_reverse($projectionDecision->getSubdecisions()->toArray()) as $subDecision) {
            $this->deleteSubDecision($subDecision);
        }

        $this->emWeb->remove($projectionDecision);
    }

    public function deleteSubDecision(ProjectionSubDecision $subDecision): void
    {
        if ($subDecision instanceof ProjectionSubDecision\Annulment) {
            if ($this->subDecisionService->stillReferences($subDecision)) {
                $this->unannulDecision($subDecision->target);
            }
        } else {
            // Deleting a subdecision undoes its effects in exactly the same way that annulling it does.
            $this->subDecisionService->revertRelated($subDecision);

            // On top of that, the subdecision is about to disappear, so the references to it must be dropped as well.
            // One that no longer has the subdecision it points at has nothing to drop; it only needs the revert above.
            if ($this->subDecisionService->stillReferences($subDecision)) {
                switch (true) {
                    case $subDecision instanceof ProjectionSubDecision\Discharge:
                        $subDecision->installation->clearDischarge();
                        break;

                    case $subDecision instanceof ProjectionSubDecision\Board\Release:
                        $subDecision->installation->clearRelease();
                        break;

                    case $subDecision instanceof ProjectionSubDecision\Board\Discharge:
                        $subDecision->installation->clearDischarge();
                        break;

                    case $subDecision instanceof ProjectionSubDecision\Key\Withdrawal:
                        $subDecision->granting->clearWithdrawal();
                        break;
                }
            }

            // A body keeps a list of the decisions it was shaped by, and that list prevents the row from being deleted
            // until the body no longer references it.
            $this->subDecisionService->detachFromBodies($subDecision);
        }

        $this->emWeb->remove($subDecision);
    }

    /**
     * The class an entity actually is, rather than the class of its proxy.
     *
     * Doctrine creates proxies for entities it has not loaded yet, and those are subclasses in a namespace of their
     * own, so the kind of subdecision cannot be read from the proxy alone.
     *
     * @return class-string
     */
    private function realClass(object $entity): string
    {
        if ($entity instanceof Proxy) {
            /** @var class-string $parent */
            $parent = get_parent_class($entity);

            return $parent;
        }

        return $entity::class;
    }

    /**
     * Find the projection's member for a database member. Because projection members are generated from what happens
     * in the `Member` domain, this cannot return `null`.
     */
    public function findMember(RegisterMember $member): ProjectionMember
    {
        $projectionMember = $this->emWeb->getRepository(ProjectionMember::class)
            ->find($member->lidnr);

        if (null === $projectionMember) {
            throw new LogicException(
                sprintf(
                    'Member %d does not exist in the projection',
                    $member->lidnr,
                ),
            );
        }

        return $projectionMember;
    }

    /**
     * Report a decision that failed to project by email.
     */
    public function sendDecisionExceptionMail(
        Throwable $e,
        RegisterDecision $decision,
    ): void {
        $meeting = $decision->meeting;
        $body = <<<BODYTEXT
            Hallo Belangrijke Database Mensen,

            Ik ben een fout tegen gekomen tijdens het proces:

            {$e->getMessage()}

            Dit gebeurde tijdens het proces van onderstaand besluit:
            {$meeting->type->value} {$meeting->getNumber()}.{$decision->point}.{$decision->number}.

            Met vriendelijke groet,

            De GEWIS Database

            PS: extra info over de fout:

            {$e->getTraceAsString()}
            BODYTEXT;

        $email = new Email()
            ->to(new Address($this->mailToReportErrorAddress, $this->mailToReportErrorName))
            ->subject('Database fout')
            ->text($body);

        $this->mailer->send($email);
    }
}
