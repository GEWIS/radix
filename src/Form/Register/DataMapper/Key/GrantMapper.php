<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper\Key;

use App\Entity\Register\Decision;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Key\Granting;
use App\Form\Register\DataMapper\AbstractDecisionMapper;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

class GrantMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $grantee = $forms['grantee']->getData();
        $until = $forms['until']->getData();

        if (
            !$grantee instanceof Member
            || !$until instanceof DateTimeImmutable
        ) {
            return;
        }

        $granting = new Granting();
        $granting->sequence = 1;
        $granting->setMember($grantee);
        $granting->until = $until;
        $granting->setDecision($decision);
    }
}
