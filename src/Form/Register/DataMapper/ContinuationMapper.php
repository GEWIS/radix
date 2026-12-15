<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Continuation;
use App\Entity\Register\SubDecision\Foundation;
use Override;
use Symfony\Component\Form\FormInterface;

class ContinuationMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface<mixed>> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $foundation = $forms['subdecision']->getData();

        if (!$foundation instanceof Foundation) {
            return;
        }

        $continuation = new Continuation();
        $continuation->foundation = $foundation;
        $continuation->sequence = 1;
        $continuation->setDecision($decision);
    }
}
