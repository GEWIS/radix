<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Financial\Budget;
use App\Entity\Register\SubDecision\Financial\Statement;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

use function is_string;

class BudgetMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $name = $forms['name']->getData();
        $date = $forms['date']->getData();
        $author = $forms['author']->getData();
        $version = $forms['version']->getData();

        if (
            !is_string($name)
            || !$date instanceof DateTimeImmutable
            || !$author instanceof Member
            || !is_string($version)
        ) {
            return;
        }

        $subdecision = 'budget' === $forms['type']->getData()
            ? new Budget()
            : new Statement();

        $subdecision->sequence = 1;
        $subdecision->date = $date;
        $subdecision->name = $name;
        $subdecision->setMember($author);
        $subdecision->version = $version;
        $subdecision->approval = (bool) $forms['approve']->getData();
        $subdecision->changes = (bool) $forms['changes']->getData();
        $subdecision->setDecision($decision);
    }
}
