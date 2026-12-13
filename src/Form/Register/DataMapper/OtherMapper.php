<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Other;
use Override;
use Symfony\Component\Form\FormInterface;

use function is_string;

class OtherMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $contentNL = $forms['contentNL']->getData();
        $contentEN = $forms['contentEN']->getData();

        if (
            !is_string($contentNL)
            || !is_string($contentEN)
        ) {
            return;
        }

        $subdecision = new Other();
        $subdecision->sequence = 1;
        $subdecision->contentNL = $contentNL;
        $subdecision->contentEN = $contentEN;
        $subdecision->setDecision($decision);
    }
}
