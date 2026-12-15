<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Member;

use App\Entity\Register\Decision;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Member\Warning;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use Override;
use Symfony\Component\Form\FormInterface;

class WarningMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface<mixed>> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $member = $forms['member']->getData();

        if (!$member instanceof Member) {
            return;
        }

        $warning = new Warning();
        $warning->sequence = 1;
        $warning->setMember($member);
        $warning->setDecision($decision);
    }
}
