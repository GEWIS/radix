<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Organ as ProjectionOrgan;
use App\Entity\Association\OrganMember as ProjectionOrganMember;
use App\Entity\Association\SubDecision\Abrogation as ProjectionAbrogation;
use App\Entity\Association\SubDecision\Discharge as ProjectionDischarge;
use App\Entity\Association\SubDecision\Foundation as ProjectionFoundation;
use App\Entity\Association\SubDecision\Installation as ProjectionInstallation;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class OrganService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
    ) {
    }

    public function generateFoundation(ProjectionFoundation $foundation): ProjectionOrgan
    {
        // Check whether the foundation already has an organ.
        $rp = new ReflectionProperty(
            ProjectionFoundation::class,
            'organ',
        );
        if ($rp->isInitialized($foundation)) {
            $projectionOrgan = $foundation->organ;
        } else {
            $projectionOrgan = null;
        }

        if (null === $projectionOrgan) {
            $projectionOrgan = new ProjectionOrgan();
            $projectionOrgan->foundation = $foundation;
            $foundation->organ = $projectionOrgan;
        }

        $projectionOrgan->abbr = $foundation->abbr;
        $projectionOrgan->name = $foundation->name;
        $projectionOrgan->type = $foundation->organType;
        $projectionOrgan->foundationDate = $foundation->decision->meeting->date;

        $projectionOrgan->addSubdecision($foundation);

        $this->emWeb->persist($projectionOrgan);

        return $projectionOrgan;
    }

    public function generateAbrogation(ProjectionAbrogation $ref): void
    {
        $rp = new ReflectionProperty(
            ProjectionFoundation::class,
            'organ',
        );
        if ($rp->isInitialized($ref->foundation)) {
            $projectionOrgan = $ref->foundation->organ;
        } else {
            $projectionOrgan = null;
        }

        if (null === $projectionOrgan) {
            // The organ is not set on a foundation that has not been saved yet.
            $repo = $this->emWeb->getRepository(ProjectionOrgan::class);
            $projectionOrgan = $repo->findOneBy([
                'foundation' => $ref->foundation,
            ]);

            if (null === $projectionOrgan) {
                throw new LogicException('Abrogation without Organ');
            }
        }

        $abrogationDate = $ref->decision->meeting->date;
        $projectionOrgan->abrogationDate = $abrogationDate;

        // Abolishing an organ discharges the members still in it; there is no separate decision for that.
        foreach ($projectionOrgan->getMembers() as $organMember) {
            if (null !== $organMember->dischargeDate) {
                continue;
            }

            $organMember->dischargeDate = $abrogationDate;
            $this->emWeb->persist($organMember);
        }

        $projectionOrgan->addSubdecision($ref);

        $this->emWeb->persist($projectionOrgan);
    }

    public function generateInstallation(ProjectionInstallation $ref): void
    {
        $repo = $this->emWeb->getRepository(ProjectionOrgan::class);
        $rp = new ReflectionProperty(
            ProjectionInstallation::class,
            'organMember',
        );
        if ($rp->isInitialized($ref)) {
            $organMember = $ref->organMember;
        } else {
            $organMember = null;
        }

        $rp = new ReflectionProperty(
            ProjectionFoundation::class,
            'organ',
        );
        if ($rp->isInitialized($ref->foundation)) {
            $projectionOrgan = $ref->foundation->organ;
        } else {
            $projectionOrgan = null;
        }

        if (null === $projectionOrgan) {
            // The organ is not set on a foundation that has not been saved yet.
            $projectionOrgan = $repo->findOneBy([
                'foundation' => $ref->foundation,
            ]);

            if (null === $projectionOrgan) {
                throw new LogicException('Installation without Organ');
            }
        }

        if (null === $organMember) {
            $organMember = new ProjectionOrganMember();
            $organMember->organ = $projectionOrgan;
            $organMember->member = $ref->getMember();
            $function = $ref->function;

            $organMember->function = $function;
            $organMember->installDate = $ref->decision->meeting->date;
        }

        $organMember->installation = $ref;
        $ref->organMember = $organMember;
        $projectionOrgan->addMember($organMember);
        $discharge = $ref->discharge;

        if (null !== $discharge) {
            $organMember->dischargeDate = $discharge->decision->meeting->date;

            $projectionOrgan->addSubdecision($discharge);
        }

        if (
            null !== $projectionOrgan->abrogationDate
            && null === $organMember->dischargeDate
        ) {
            $organMember->dischargeDate = $projectionOrgan->abrogationDate;
        }

        $projectionOrgan->addSubdecision($ref);

        $this->emWeb->persist($organMember);
    }

    public function generateDischarge(ProjectionDischarge $ref): void
    {
        // The installation's organMember is the inverse side of the relation; it is only hydrated when the installation
        // is (re)loaded in a fresh session. Within a single session (e.g. seeding, where the install and discharge are
        // processed back-to-back) it is not, so look the OrganMember up by its installation instead.
        $rp = new ReflectionProperty(
            ProjectionInstallation::class,
            'organMember',
        );
        if ($rp->isInitialized($ref->installation)) {
            $organMember = $ref->installation->organMember;
        } else {
            $organMember = $this->emWeb->getRepository(ProjectionOrganMember::class)
                ->findOneBy(['installation' => $ref->installation]);
        }

        if (null === $organMember) {
            // The installation this discharge undoes never took effect, so there is no member in the body to discharge.
            // That is what the register says whenever the installation was annulled before this point.
            return;
        }

        $rp = new ReflectionProperty(
            ProjectionFoundation::class,
            'organ',
        );
        if ($rp->isInitialized($organMember->installation->foundation)) {
            $projectionOrgan = $organMember->installation->foundation->organ;
        } else {
            $projectionOrgan = null;
        }

        if (null === $projectionOrgan) {
            // The organ is not set on a foundation that has not been saved yet.
            $projectionOrgan = $this->emWeb->getRepository(ProjectionOrgan::class)->findOneBy([
                'foundation' => $organMember->installation->foundation,
            ]);

            if (null === $projectionOrgan) {
                throw new LogicException('Discharge without Organ');
            }
        }

        $organMember->dischargeDate = $ref->decision->meeting->date;

        $projectionOrgan->addSubdecision($ref);

        $this->emWeb->persist($organMember);
    }
}
