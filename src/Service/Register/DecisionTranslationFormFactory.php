<?php

declare(strict_types=1);

namespace App\Service\Register;

use App\Entity\Register\Enums\MeetingTypes;
use App\Form\Register\OtherTranslationType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

use function sprintf;

/**
 * The inline translation form shown for one untranslated decision, shared by the translation page component and
 * the action that handles its submission.
 */
final readonly class DecisionTranslationFormFactory
{
    public function __construct(private FormFactoryInterface $formFactory)
    {
    }

    /**
     * Named after the decision: a page contains one of these per decision, and two forms of the same name would
     * receive each other's fields.
     */
    public function name(
        MeetingTypes $type,
        int $number,
        int $point,
        int $decision,
        int $sequence,
    ): string {
        return sprintf(
            'translation_%s_%d_%d_%d_%d',
            $type->value,
            $number,
            $point,
            $decision,
            $sequence,
        );
    }

    /**
     * @return FormInterface<array<string, mixed>|null>
     */
    public function create(
        MeetingTypes $type,
        int $number,
        int $point,
        int $decision,
        int $sequence,
        string $action,
    ): FormInterface {
        return $this->formFactory->createNamed(
            $this->name(
                $type,
                $number,
                $point,
                $decision,
                $sequence,
            ),
            OtherTranslationType::class,
            null,
            ['action' => $action],
        );
    }
}
