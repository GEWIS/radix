<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Board;

use App\Entity\Register\Decision;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Board\Installation;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

class InstallMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $member = $forms['member']->getData();
        $function = $forms['function']->getData();
        $date = $forms['date']->getData();

        if (
            !$member instanceof Member
            || !$function instanceof BoardFunctions
            || !$date instanceof DateTimeImmutable
        ) {
            return;
        }

        $installation = new Installation();
        $installation->sequence = 1;
        $installation->setMember($member);
        $installation->function = $function;
        $installation->date = $date;
        $installation->setDecision($decision);
    }
}
