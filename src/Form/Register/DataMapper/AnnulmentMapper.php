<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Annulment;
use Override;
use Symfony\Component\Form\FormInterface;

class AnnulmentMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $target = $forms['fdecision']->getData();

        if (!$target instanceof Decision) {
            return;
        }

        $annulment = new Annulment();
        $annulment->target = $target;
        $annulment->sequence = 0;
        $annulment->setDecision($decision);
    }
}
