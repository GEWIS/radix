<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Keyholder;
use App\Entity\Association\SubDecision\Key\Granting as ProjectionKeyGranting;
use App\Entity\Association\SubDecision\Key\Withdrawal as ProjectionKeyWithdrawal;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class KeyholderService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
    ) {
    }

    public function generateGranting(ProjectionKeyGranting $granting): Keyholder
    {
        $keyholder = $this->findKeyholder($granting);

        if (null === $keyholder) {
            $keyholder = new Keyholder();
            $keyholder->grantingDec = $granting;
            $granting->keyholder = $keyholder;
        }

        $keyholder->member = $granting->getMember();
        $keyholder->expirationDate = $granting->until;

        $this->emWeb->persist($keyholder);

        return $keyholder;
    }

    public function generateWithdrawal(ProjectionKeyWithdrawal $withdrawal): void
    {
        $keyholder = $this->findKeyholder($withdrawal->granting);

        if (null === $keyholder) {
            // The granting this withdrawal undoes never took effect, so there is no key to withdraw. That is
            // what the register says whenever the granting was annulled before this point.
            return;
        }

        $keyholder->withdrawnDate = $withdrawal->withdrawnOn;

        $this->emWeb->persist($keyholder);
    }

    /**
     * Find the keyholder a granting brought into being, if it has one.
     *
     * The granting's keyholder is the inverse side of the relation; it is only hydrated when the granting is
     * (re)loaded in a fresh session. Within a single session it is kept in step by hand, but a granting that was
     * never granted here has neither, so fall back to looking the keyholder up by its granting.
     */
    private function findKeyholder(ProjectionKeyGranting $granting): ?Keyholder
    {
        $rp = new ReflectionProperty(
            ProjectionKeyGranting::class,
            'keyholder',
        );

        if ($rp->isInitialized($granting)) {
            return $granting->keyholder;
        }

        return $this->emWeb->getRepository(Keyholder::class)
            ->findOneBy(['grantingDec' => $granting]);
    }
}
