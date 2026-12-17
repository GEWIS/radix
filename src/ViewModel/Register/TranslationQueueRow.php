<?php

declare(strict_types=1);

namespace App\ViewModel\Register;

use App\Entity\Register\SubDecision\Other;
use Symfony\Component\Form\FormView;

use function sprintf;

/**
 * One record in a queue of records that still lack a translation: the reference that identifies it, its
 * original text, and the inline form that writes the translation.
 */
final readonly class TranslationQueueRow
{
    public function __construct(
        public string $formName,
        public string $reference,
        public string $sourceContent,
        public FormView $form,
    ) {
    }

    public static function fromSubDecision(
        Other $other,
        FormView $form,
        string $formName,
    ): self {
        return new self(
            $formName,
            sprintf(
                '%s %d.%d.%d',
                $other->getMeetingType()->value,
                $other->getMeetingNumber(),
                $other->getDecisionPoint(),
                $other->getDecisionNumber(),
            ),
            $other->contentNL,
            $form,
        );
    }
}
