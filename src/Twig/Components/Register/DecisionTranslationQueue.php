<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\User\Enums\UserRoles;
use App\Service\Register\DecisionTranslationFormFactory;
use App\Service\Register\Meeting;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use App\ViewModel\Register\TranslationQueueRow;
use Override;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * The queue of free-text decisions that still lack an English translation, paged through the live component.
 *
 * A submitted form whose validation failed is handed in for the row it belongs to, so its errors stay on that row.
 * Once the component re-renders for a page change, the row forms are rebuilt fresh.
 *
 * @extends AbstractPaginatedOverview<TranslationQueueRow>
 */
#[AsLiveComponent(
    name: 'Register:DecisionTranslationQueue',
    template: 'components/Register/DecisionTranslationQueue.html.twig',
)]
#[IsGranted(UserRoles::Board->value)]
#[IsGranted(UserRoles::RegisterAdmin->value)]
final class DecisionTranslationQueue extends AbstractPaginatedOverview
{
    /** The form view returned for the row whose submission failed validation, if any. */
    public ?FormView $submittedForm = null;

    /** The name matching {@see self::$submittedForm} to its decision row. */
    public ?string $submittedFormName = null;

    public function __construct(
        private readonly Meeting $meetingService,
        private readonly DecisionTranslationFormFactory $formFactory,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
        // The translation page has always opened on 25 rows a page; the base class default is 10.
        $this->pageSize = 25;
    }

    /**
     * @return ResultPage<TranslationQueueRow>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $result = $this->meetingService->getUntranslatedDecisions(
            $page,
            $pageSize,
        );
        $rows = [];

        foreach ($result['items'] as $subdecision) {
            $type = $subdecision->getMeetingType();
            $number = $subdecision->getMeetingNumber();
            $point = $subdecision->getDecisionPoint();
            $decision = $subdecision->getDecisionNumber();
            $sequence = $subdecision->sequence;
            $name = $this->formFactory->name(
                $type,
                $number,
                $point,
                $decision,
                $sequence,
            );

            if (
                null !== $this->submittedForm
                && $this->submittedFormName === $name
            ) {
                $form = $this->submittedForm;
            } else {
                $action = $this->urlGenerator->generate(
                    'decision_decision_translate',
                    [
                        'type' => $type->value,
                        'number' => $number,
                        'point' => $point,
                        'decision' => $decision,
                        'sequence' => $sequence,
                        'page' => $page,
                        'pageSize' => $pageSize,
                    ],
                );
                $form = $this->formFactory->create(
                    $type,
                    $number,
                    $point,
                    $decision,
                    $sequence,
                    $action,
                )->createView();
            }

            $rows[] = TranslationQueueRow::fromSubDecision(
                $subdecision,
                $form,
                $name,
            );
        }

        return new ResultPage(
            $rows,
            $result['total'],
        );
    }
}
