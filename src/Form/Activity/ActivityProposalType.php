<?php

declare(strict_types=1);

namespace App\Form\Activity;

use App\Entity\Activity\ActivityProposal;
use App\Entity\Activity\Enums\TimeOfDay;
use App\Entity\Activity\OptionPeriod;
use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Activity\OptionPeriodRepository;
use App\Repository\Association\BodyRepository;
use App\Service\Activity\ProposalLimitResolver;
use DateTimeImmutable;
use Override;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_values;
use function in_array;
use function intval;
use function Symfony\Component\Translation\t;

/**
 * A body putting an activity forward with the days it could fall on.
 *
 * The rules that need more than one field are in a `POST_SUBMIT` listener, the way
 * {@see \App\Form\Activity\ActivityFlow\SignupListStepType} does it, since this repository has no custom constraint
 * classes. Four of them:
 *
 *  - the round has to be taking proposals, unless the board is doing the proposing;
 *  - the body has to have room left, counting everything but the proposal being edited, or a body on its last slot
 *    could never save a change to the one that used it;
 *  - every day has to fall inside the round and run forwards, and still be in the future;
 *  - the body has to be one the person may act for, re-checked here because the choice list is only a list.
 *
 * The allowance is checked once more where it is written ({@see \App\Service\Activity\ActivityProposalManager}):
 * counting here and inserting later is two steps, and two people from one body can pass both.
 *
 * @extends AbstractType<ActivityProposal>
 */
class ActivityProposalType extends AbstractType
{
    public function __construct(
        private readonly Security $security,
        private readonly BodyRepository $bodyRepository,
        private readonly OptionPeriodRepository $optionPeriodRepository,
        private readonly ProposalLimitResolver $limitResolver,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Override]
    public function buildForm(
        FormBuilderInterface $builder,
        array $options,
    ): void {
        $selectableBodies = $this->selectableBodies();
        $isBoard = $this->security->isGranted(UserRoles::Board->value);

        $builder
            ->add(
                'body',
                EntityType::class,
                [
                    'label' => t('Body'),
                    'class' => Body::class,
                    'choices' => $selectableBodies,
                    'choice_label' => 'abbr',
                    'autocomplete' => true,
                    // Only the board may leave this empty, which is how it proposes an activity it hosts itself.
                    'required' => !$isBoard,
                    'placeholder' => $isBoard ? t('The board itself') : t('Select a body'),
                    'constraints' => $isBoard
                        ? []
                        : [new NotNull(message: 'Pick the body that would host this activity.')],
                ],
            )
            ->add(
                'period',
                EntityType::class,
                [
                    'label' => t('Round'),
                    'class' => OptionPeriod::class,
                    'choices' => $this->selectablePeriods($isBoard),
                    'choice_label' => 'name',
                    'placeholder' => t('Select a round'),
                    'constraints' => [new NotNull(message: 'Pick the round this is for.')],
                ],
            )
            ->add(
                'name',
                TextType::class,
                [
                    'label' => t('Working title'),
                    'help' => t('Everyone reads this on the calendar, so make it say what the activity is.'),
                    'constraints' => [
                        new NotBlank(message: 'Give the activity a name.'),
                        new Length(
                            min: 2,
                            max: 128,
                            minMessage: 'The name should be at least {{ limit }} characters.',
                            maxMessage: 'The name should be at most {{ limit }} characters.',
                        ),
                    ],
                ],
            )
            ->add(
                'description',
                TextareaType::class,
                [
                    'label' => t('Anything the board should know'),
                    'help' => t('A dependency on somebody outside the association, how big it is, why this day.'),
                    'required' => false,
                    'attr' => ['rows' => 3],
                ],
            )
            ->add(
                'dateOptions',
                CollectionType::class,
                [
                    'label' => t('Days it could be on'),
                    'entry_type' => ActivityDateOptionType::class,
                    'entry_options' => ['label' => false],
                    'allow_add' => true,
                    'allow_delete' => true,
                    'by_reference' => false,
                    'prototype' => true,
                    'prototype_name' => '__option__',
                    'block_prefix' => 'date_option_collection',
                    'constraints' => [
                        new Count(
                            min: 1,
                            max: ActivityProposal::MAX_DATE_OPTIONS,
                            minMessage: 'Put forward at least one day.',
                            maxMessage: 'Put forward at most {{ limit }} days for one activity.',
                        ),
                    ],
                ],
            );

        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            function (FormEvent $event) use ($selectableBodies, $isBoard): void {
                $this->validateProposal(
                    $event,
                    $selectableBodies,
                    $isBoard,
                );
            },
        );
    }

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ActivityProposal::class]);
    }

    /**
     * @param Body[] $selectableBodies
     */
    private function validateProposal(
        FormEvent $event,
        array $selectableBodies,
        bool $isBoard,
    ): void {
        $proposal = $event->getData();
        $form = $event->getForm();

        if (!$proposal instanceof ActivityProposal) {
            return;
        }

        // The days are in the order the body put them in, which is its order of preference. Numbering them here keeps
        // that order without asking anybody to fill in a number.
        $position = 1;
        foreach ($proposal->getDateOptions() as $dateOption) {
            $dateOption->position = $position;
            ++$position;
        }

        $period = $form->get('period')->getData();

        if (!$period instanceof OptionPeriod) {
            return;
        }

        $this->guardSubmissionWindow(
            $form,
            $period,
            $isBoard,
        );
        $this->guardBody(
            $form,
            $proposal,
            $selectableBodies,
            $isBoard,
        );
        $this->guardAllowance(
            $form,
            $proposal,
            $period,
            $isBoard,
        );
        $this->guardDays(
            $form,
            $period,
        );
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function guardSubmissionWindow(
        FormInterface $form,
        OptionPeriod $period,
        bool $isBoard,
    ): void {
        if (
            $isBoard
            || $period->isOpenAt(new DateTimeImmutable())
        ) {
            return;
        }

        $form->get('period')->addError(new FormError(
            $this->translator->trans(
                'This round is not taking proposals at the moment.',
                [],
                'validators',
            ),
        ));
    }

    /**
     * The choice list is only a list; the body that ends up on a proposal is what determines who may edit it
     * afterwards, so it is checked again here.
     *
     * @param FormInterface<mixed> $form
     * @param Body[]               $selectableBodies
     */
    private function guardBody(
        FormInterface $form,
        ActivityProposal $proposal,
        array $selectableBodies,
        bool $isBoard,
    ): void {
        $body = $proposal->body;

        if (null === $body) {
            if ($isBoard) {
                return;
            }

            // NotNull already reported it; the error is not repeated here.
            return;
        }

        $allowed = [];
        foreach ($selectableBodies as $selectable) {
            $allowed[] = intval($selectable->id);
        }

        if (
            in_array(
                intval($body->id),
                $allowed,
                true,
            )
        ) {
            return;
        }

        $form->get('body')->addError(new FormError(
            $this->translator->trans(
                'You cannot propose an activity for this body.',
                [],
                'validators',
            ),
        ));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function guardAllowance(
        FormInterface $form,
        ActivityProposal $proposal,
        OptionPeriod $period,
        bool $isBoard,
    ): void {
        $body = $proposal->body;

        // No limit applies to an activity the board hosts itself.
        if (null === $body) {
            return;
        }

        $allowance = $this->limitResolver->allowanceFor(
            $body,
            $period,
            $proposal,
        );

        if (!$allowance->isExhausted()) {
            return;
        }

        $form->get('body')->addError(new FormError(
            $this->translator->trans(
                'This body has already put forward everything it may in this round.',
                [],
                'validators',
            ),
        ));

        if (!$isBoard) {
            return;
        }

        // The board may exceed its own limits, so tell it what it is overriding rather than only that it cannot.
        $form->get('body')->addError(new FormError($this->translator->trans(
            'The limit is %maximum% and %used% have been used.',
            [
                '%maximum%' => $allowance->maximum,
                '%used%' => $allowance->used,
            ],
            'validators',
        )));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function guardDays(
        FormInterface $form,
        OptionPeriod $period,
    ): void {
        $today = new DateTimeImmutable('today');

        foreach ($form->get('dateOptions') as $row) {
            $begins = $row->get('beginsAt')->getData();
            $ends = $row->get('endsAt')->getData();
            $timeOfDay = $row->get('timeOfDay')->getData();

            // A row missing a day was already reported by NotBlank, and the entity's property was never written.
            if (
                !$begins instanceof DateTimeImmutable
                || !$ends instanceof DateTimeImmutable
            ) {
                continue;
            }

            if ($ends < $begins) {
                $row->get('endsAt')->addError(new FormError($this->translator->trans(
                    'A day cannot end before it starts.',
                    [],
                    'validators',
                )));

                continue;
            }

            if (
                TimeOfDay::MultipleDays !== $timeOfDay
                && $begins->format('Y-m-d') !== $ends->format('Y-m-d')
            ) {
                $row->get('endsAt')->addError(new FormError($this->translator->trans(
                    'Multiple days can only be selected with the "Multiple days" part of the day.',
                    [],
                    'validators',
                )));

                continue;
            }

            if ($begins < $today) {
                $row->get('beginsAt')->addError(new FormError($this->translator->trans(
                    'That day has already been.',
                    [],
                    'validators',
                )));

                continue;
            }

            if (
                $period->covers(
                    $begins,
                    $ends,
                )
            ) {
                continue;
            }

            $row->get('beginsAt')->addError(new FormError($this->translator->trans(
                'This round only covers %from% to %until%.',
                [
                    '%from%' => $period->startsAt->format('d-m-Y'),
                    '%until%' => $period->endsAt->format('d-m-Y'),
                ],
                'validators',
            )));
        }
    }

    /**
     * The bodies the person may put an activity forward for: every active body for the board, otherwise the bodies
     * they are currently installed in, mirroring {@see \App\Security\Activity\ActivityProposalVoter}.
     *
     * @return Body[]
     */
    private function selectableBodies(): array
    {
        if ($this->security->isGranted(UserRoles::Board->value)) {
            return $this->bodyRepository->findActive();
        }

        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return [];
        }

        $bodies = [];
        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            $body = $installation->body;
            $bodies[intval($body->id)] = $body;
        }

        return array_values($bodies);
    }

    /**
     * @return OptionPeriod[]
     */
    private function selectablePeriods(bool $isBoard): array
    {
        if ($isBoard) {
            return $this->optionPeriodRepository->findCurrentAndUpcoming(new DateTimeImmutable());
        }

        return $this->optionPeriodRepository->findOpenAt(new DateTimeImmutable());
    }
}
