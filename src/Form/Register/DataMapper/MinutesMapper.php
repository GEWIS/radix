<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Minutes;
use Override;
use Symfony\Component\Form\FormInterface;

class MinutesMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $target = $forms['fmeeting']->getData();
        $author = $forms['author']->getData();

        if (
            !$target instanceof Meeting
            || !$author instanceof Member
        ) {
            return;
        }

        $subdecision = new Minutes();
        $subdecision->setTarget($target);
        $subdecision->setMember($author);
        $subdecision->approval = (bool) $forms['approve']->getData();
        $subdecision->changes = (bool) $forms['changes']->getData();
        $subdecision->setDecision($decision);
        $subdecision->sequence = 1;
    }
}
