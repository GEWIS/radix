<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Board;

use App\Entity\Register\Decision;
use App\Entity\Register\SubDecision\Board\Installation;
use App\Entity\Register\SubDecision\Board\Release;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

class ReleaseMapper extends AbstractDecisionMapper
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
        $date = $forms['date']->getData();

        if (
            !$installation instanceof Installation
            || !$date instanceof DateTimeImmutable
        ) {
            return;
        }

        $release = new Release();
        $release->sequence = 1;
        $release->installation = $installation;
        $release->date = $date;
        $release->setDecision($decision);
    }
}
