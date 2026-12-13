<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Key;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Key\Granting;
use App\Entity\Register\SubDecision\Key\Withdrawal;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

class WithdrawMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $granting = $forms['subdecision']->getData();
        $withdrawOn = $forms['withdrawOn']->getData();

        if (
            !$granting instanceof Granting
            || !$withdrawOn instanceof DateTimeImmutable
        ) {
            return;
        }

        $withdrawal = new Withdrawal();
        $withdrawal->sequence = 1;
        $withdrawal->granting = $granting;
        $withdrawal->withdrawnOn = $withdrawOn;
        $withdrawal->setDecision($decision);
    }
}
