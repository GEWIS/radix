<?php

declare(strict_types=1);

namespace App\Service\Activity;

use App\Entity\Activity\ActivityProposal;
use App\Entity\Activity\Enums\ProposalLimitSource;
use App\Entity\Activity\OptionPeriod;
use App\Entity\Association\Body;
use App\Repository\Activity\ActivityProposalRepository;
use App\Repository\Activity\PeriodProposalLimitRepository;
use App\Repository\Activity\ProposalLimitRepository;
use App\ViewModel\Activity\ProposalAllowance;

/**
 * Computes how many activities a body may put forward in an option period, and how many of those it has used.
 *
 * A ladder from the most specific rule to the least: an exception the board wrote for this body in this period, then
 * one it wrote for this body full stop, then the number the board set for this period, then the number every body
 * gets. Nothing is written down in advance, so a rule that was never written does not match and the next rung
 * applies. A body with no rows anywhere therefore gets the ordinary number, and zero only happens when the board
 * writes it down on purpose.
 *
 * Deciding who may act for which body, and whether the period is even open, is left to the callers.
 */
final readonly class ProposalLimitResolver
{
    public function __construct(
        private PeriodProposalLimitRepository $periodLimitRepository,
        private ProposalLimitRepository $limitRepository,
        private ActivityProposalRepository $proposalRepository,
        private int $defaultMaxProposals,
    ) {
    }

    /**
     * The allowance of one body in one period.
     *
     * A proposal may be left out of the count, which is what an edit needs: a body on its last slot must still be able
     * to save a change to the proposal that used it.
     */
    public function allowanceFor(
        Body $body,
        OptionPeriod $period,
        ?ActivityProposal $excluding = null,
    ): ProposalAllowance {
        return $this->decide(
            $this->periodLimitRepository->findForPeriodAndBody(
                $period,
                $body,
            )?->maxProposals,
            $this->limitRepository->findForBody($body)?->maxProposals,
            $period,
            $this->proposalRepository->countForPeriodAndBody(
                $period,
                $body,
                $excluding,
            ),
        );
    }

    /**
     * The same for a set of bodies, in a fixed number of queries however many bodies there are. The body picker lists
     * every body the user may act for, so this must not grow with that list.
     *
     * @param Body[] $bodies
     *
     * @return array<int, ProposalAllowance> keyed by body
     */
    public function allowancesFor(
        array $bodies,
        OptionPeriod $period,
    ): array {
        $periodLimits = $this->periodLimitRepository->findForPeriodAndBodies(
            $period,
            $bodies,
        );
        $standingLimits = $this->limitRepository->findForBodies($bodies);
        $used = $this->proposalRepository->countPerBodyForPeriod(
            $period,
            $bodies,
        );

        $allowances = [];
        foreach ($bodies as $body) {
            $bodyId = $body->id;

            if (null === $bodyId) {
                continue;
            }

            $allowances[$bodyId] = $this->decide(
                ($periodLimits[$bodyId] ?? null)?->maxProposals,
                ($standingLimits[$bodyId] ?? null)?->maxProposals,
                $period,
                $used[$bodyId] ?? 0,
            );
        }

        return $allowances;
    }

    /**
     * The ladder itself, in one place, so the single-body result and the batch result cannot differ.
     */
    private function decide(
        ?int $periodOverride,
        ?int $standingOverride,
        OptionPeriod $period,
        int $used,
    ): ProposalAllowance {
        if (null !== $periodOverride) {
            return new ProposalAllowance(
                $periodOverride,
                $used,
                ProposalLimitSource::PeriodOverride,
            );
        }

        if (null !== $standingOverride) {
            return new ProposalAllowance(
                $standingOverride,
                $used,
                ProposalLimitSource::StandingOverride,
            );
        }

        $periodDefault = $period->defaultMaxProposals;

        if (null !== $periodDefault) {
            return new ProposalAllowance(
                $periodDefault,
                $used,
                ProposalLimitSource::PeriodDefault,
            );
        }

        return new ProposalAllowance(
            $this->defaultMaxProposals,
            $used,
            ProposalLimitSource::GlobalDefault,
        );
    }
}
