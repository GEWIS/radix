<?php

declare(strict_types=1);

namespace App\Form\Register\DataMapper;

use App\Entity\Register\Decision;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\BodyRegulation;
use DateTimeImmutable;
use Override;
use Symfony\Component\Form\FormInterface;

use function is_string;

class BodyRegulationMapper extends AbstractDecisionMapper
{
    /**
     * @param array<string, FormInterface> $forms
     */
    #[Override]
    protected function mapSubDecisions(
        array $forms,
        Decision $decision,
    ): void {
        $bodyType = $forms['type']->getData();
        $abbr = $forms['abbr']->getData();
        $date = $forms['date']->getData();
        $author = $forms['author']->getData();
        $version = $forms['version']->getData();

        if (
            !$bodyType instanceof BodyTypes
            || !is_string($abbr)
            || !$date instanceof DateTimeImmutable
            || !$author instanceof Member
            || !is_string($version)
        ) {
            return;
        }

        // Only bodies that can have body regulations at all. The form rejects the others with a message of their
        // own, so building nothing here leaves that message as the only error.
        if (!$bodyType->hasBodyRegulations()) {
            return;
        }

        $subdecision = new BodyRegulation();
        $subdecision->sequence = 1;
        $subdecision->bodyType = $bodyType;
        $subdecision->date = $date;
        $subdecision->abbr = $abbr;
        $subdecision->setMember($author);
        $subdecision->version = $version;
        $subdecision->approval = (bool) $forms['approve']->getData();
        $subdecision->changes = (bool) $forms['changes']->getData();
        $subdecision->setDecision($decision);
    }
}
