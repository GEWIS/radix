<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Body as ProjectionBody;
use App\Entity\Association\BodyMember as ProjectionBodyMember;
use App\Entity\Association\SubDecision\Abrogation as ProjectionAbrogation;
use App\Entity\Association\SubDecision\Discharge as ProjectionDischarge;
use App\Entity\Association\SubDecision\Foundation as ProjectionFoundation;
use App\Entity\Association\SubDecision\Installation as ProjectionInstallation;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class BodyService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
    ) {
    }

    public function generateFoundation(ProjectionFoundation $foundation): ProjectionBody
    {
        $projectionBody = $this->foundationBody($foundation);

        if (null === $projectionBody) {
            $projectionBody = new ProjectionBody();
            $projectionBody->foundation = $foundation;
            $foundation->body = $projectionBody;
        }

        $projectionBody->abbr = $foundation->abbr;
        $projectionBody->name = $foundation->name;
        $projectionBody->type = $foundation->bodyType;
        $projectionBody->foundationDate = $foundation->decision->meeting->date;

        $projectionBody->addSubdecision($foundation);

        $this->emWeb->persist($projectionBody);

        return $projectionBody;
    }

    public function generateAbrogation(ProjectionAbrogation $ref): void
    {
        $projectionBody = $this->bodyForFoundation(
            $ref->foundation,
            'Abrogation without Body',
        );

        $abrogationDate = $ref->decision->meeting->date;
        $projectionBody->abrogationDate = $abrogationDate;

        // Abolishing a body discharges the members still in it; there is no separate decision for that.
        foreach ($projectionBody->getMembers() as $bodyMember) {
            if (null !== $bodyMember->dischargeDate) {
                continue;
            }

            $bodyMember->dischargeDate = $abrogationDate;
            $this->emWeb->persist($bodyMember);
        }

        $projectionBody->addSubdecision($ref);

        $this->emWeb->persist($projectionBody);
    }

    public function generateInstallation(ProjectionInstallation $ref): void
    {
        $bodyMember = $this->installationBodyMember($ref);

        $projectionBody = $this->bodyForFoundation(
            $ref->foundation,
            'Installation without Body',
        );

        if (null === $bodyMember) {
            $bodyMember = new ProjectionBodyMember();
            $bodyMember->body = $projectionBody;
            $bodyMember->member = $ref->getMember();
            $function = $ref->function;

            $bodyMember->function = $function;
            $bodyMember->installDate = $ref->decision->meeting->date;
        }

        $bodyMember->installation = $ref;
        $ref->bodyMember = $bodyMember;
        $projectionBody->addMember($bodyMember);
        $discharge = $ref->discharge;

        if (null !== $discharge) {
            $bodyMember->dischargeDate = $discharge->decision->meeting->date;

            $projectionBody->addSubdecision($discharge);
        }

        if (
            null !== $projectionBody->abrogationDate
            && null === $bodyMember->dischargeDate
        ) {
            $bodyMember->dischargeDate = $projectionBody->abrogationDate;
        }

        $projectionBody->addSubdecision($ref);

        $this->emWeb->persist($bodyMember);
    }

    public function generateDischarge(ProjectionDischarge $ref): void
    {
        // The installation's bodyMember is the inverse side of the relation; it is only hydrated when the installation
        // is (re)loaded in a fresh session. Within a single session (e.g. seeding, where the install and discharge are
        // processed back-to-back) it is not, so look the BodyMember up by its installation instead.
        $bodyMember = $this->installationBodyMember($ref->installation)
            ?? $this->emWeb->getRepository(ProjectionBodyMember::class)
                ->findOneBy(['installation' => $ref->installation]);

        if (null === $bodyMember) {
            // The installation this discharge undoes never took effect, so there is no member in the body to discharge.
            // That is what the register says whenever the installation was annulled before this point.
            return;
        }

        $projectionBody = $this->bodyForFoundation(
            $bodyMember->installation->foundation,
            'Discharge without Body',
        );

        $bodyMember->dischargeDate = $ref->decision->meeting->date;

        $projectionBody->addSubdecision($ref);

        $this->emWeb->persist($bodyMember);
    }

    /**
     * The body of a foundation without touching a lazy association that was never hydrated: reading one before it is
     * initialized would make Doctrine load the row.
     */
    private function foundationBody(ProjectionFoundation $foundation): ?ProjectionBody
    {
        $rp = new ReflectionProperty(
            ProjectionFoundation::class,
            'body',
        );

        return $rp->isInitialized($foundation)
            ? $foundation->body
            : null;
    }

    /**
     * The body of a foundation, looked up by foundation when the association was never hydrated. A foundation that
     * has not been saved yet has no body row either, so the `$withoutBodyMessage` the caller supplies is thrown
     * as the exception message.
     */
    private function bodyForFoundation(
        ProjectionFoundation $foundation,
        string $withoutBodyMessage,
    ): ProjectionBody {
        $body = $this->foundationBody($foundation);

        if (null !== $body) {
            return $body;
        }

        $body = $this->emWeb->getRepository(ProjectionBody::class)->findOneBy([
            'foundation' => $foundation,
        ]);

        if (null === $body) {
            throw new LogicException($withoutBodyMessage);
        }

        return $body;
    }

    /**
     * The body member of an installation, or null when the inverse side was never hydrated.
     */
    private function installationBodyMember(ProjectionInstallation $installation): ?ProjectionBodyMember
    {
        $rp = new ReflectionProperty(
            ProjectionInstallation::class,
            'bodyMember',
        );

        return $rp->isInitialized($installation)
            ? $installation->bodyMember
            : null;
    }
}
