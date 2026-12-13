<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Board;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Board\Discharge;
use App\Entity\Register\SubDecision\Board\Installation;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use Override;
use Symfony\Component\Form\FormInterface;

class DischargeMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $installation = $forms['subdecision']->getData();

        if (!$installation instanceof Installation) {
            return;
        }

        $discharge = new Discharge();
        $discharge->sequence = 1;
        $discharge->installation = $installation;
        $discharge->setDecision($decision);
    }
}
