<?php

declare(strict_types=1);

namespace App\Form\Activity\ActivityFlow;

use App\Entity\Activity\Enums\ActivityCategories;
use App\Entity\Association\Body;
use App\Entity\Career\Company;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Form\Application\BuildsLabelChoicesTrait;
use App\Repository\Activity\ActivityLabelRepository;
use App\Repository\Application\LabelRepositoryInterface;
use App\Repository\Association\BodyRepository;
use App\Repository\Career\CompanyRepository;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatableInterface;

use function array_values;
use function assert;
use function in_array;
use function intval;
use function Symfony\Component\Translation\t;

/**
 * The body choices are the ones the user may organise for, plus whichever body the revision already has: an edit
 * must never silently drop a body the user cannot otherwise pick, and anything outside that list is refused by
 * the choice itself.
 *
 * @extends AbstractType<ActivityData>
 */
class GeneralStepType extends AbstractType
{
    use BuildsLabelChoicesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly BodyRepository $bodyRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly ActivityLabelRepository $activityLabelRepository,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    #[Override]
    public function buildForm(
        FormBuilderInterface $builder,
        array $options,
    ): void {
        $builder
            // Both have to be answered rather than left on whatever came first in the list, so the placeholder is
            // not a choice and having no organiser is one.
            ->add(
                'bodyId',
                ChoiceType::class,
                [
                    'label' => t('Organising body'),
                    'placeholder' => t('Select a body'),
                    'choices' => $this->bodyChoices($options['bound_body_id']),
                    'choice_label' => static fn (string $value, string $label): string|TranslatableInterface => (
                        ActivityData::NONE === $value ? t('No organising body') : $label
                    ),
                ],
            )
            ->add(
                'companyId',
                ChoiceType::class,
                [
                    'label' => t('Organising company'),
                    'placeholder' => t('Select a company'),
                    'choices' => $this->companyChoices(),
                    'choice_label' => static fn (string $value, string $label): string|TranslatableInterface => (
                        ActivityData::NONE === $value ? t('No organising company') : $label
                    ),
                    // A disabled field renders read-only and keeps whatever it already had on submit.
                    'disabled' => true !== $options['company_editable'],
                ],
            )
            ->add(
                'beginTime',
                DateTimeType::class,
                [
                    'label' => t('Start'),
                    'widget' => 'single_text',
                    // Once the activity is live and under way its start is in the past, so it is shown but not changed.
                    'disabled' => true === $options['schedule_locked'],
                ],
            )
            ->add(
                'endTime',
                DateTimeType::class,
                [
                    'label' => t('End'),
                    'widget' => 'single_text',
                ],
            )
            ->add(
                'category',
                EnumType::class,
                [
                    'label' => t('Category'),
                    'class' => ActivityCategories::class,
                    'choices' => ActivityCategories::selectableCases(),
                    'placeholder' => t('Select a category'),
                ],
            );

        $this->addLabelField(
            $builder,
            $options['current_label_ids'],
        );

        $builder
            ->add(
                'requireGEFLITST',
                CheckboxType::class,
                [
                    'label' => t('This activity needs a GEFLITST member to take photos'),
                    'help' => t(
                        'When this is checked, GEFLITST will be notified that this activity needs a photographer.',
                    ),
                    'required' => false,
                ],
            )
            ->add(
                'requireZettle',
                CheckboxType::class,
                [
                    'label' => t('This activity needs a Zettle for payments'),
                    'help' => t(
                        'When this is checked, the treasurer will be notified that this activity needs a Zettle.',
                    ),
                    'required' => false,
                ],
            );
    }

    /**
     * Every active body for the board, otherwise only the bodies the user is currently installed in (mirroring
     * {@see \App\Security\Application\RevisionVoter}'s rule), plus the one the revision already has.
     *
     * @return array<string, string>
     */
    private function bodyChoices(?int $boundBodyId): array
    {
        $bodies = $this->selectableBodies();
        $ids = [];

        foreach ($bodies as $body) {
            $ids[] = intval($body->id);
        }

        if (
            null !== $boundBodyId
            && !in_array(
                $boundBodyId,
                $ids,
                true,
            )
        ) {
            $bound = $this->bodyRepository->find($boundBodyId);

            if (null !== $bound) {
                $bodies[] = $bound;
            }
        }

        // Keyed by a placeholder the `choice_label` above replaces with the translated text.
        $choices = ['none' => ActivityData::NONE];

        foreach ($bodies as $body) {
            $choices[$body->abbr] = (string) intval($body->id);
        }

        return $choices;
    }

    /**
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
     * @return array<string, string>
     */
    private function companyChoices(): array
    {
        $choices = ['none' => ActivityData::NONE];

        foreach ($this->companyRepository->findAll() as $company) {
            assert($company instanceof Company);
            $choices[$company->name] = (string) intval($company->id);
        }

        return $choices;
    }

    #[Override]
    protected function labelRepository(): LabelRepositoryInterface
    {
        return $this->activityLabelRepository;
    }

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'inherit_data' => true,
            'schedule_locked' => false,
            'company_editable' => true,
            'bound_body_id' => null,
        ]);

        self::configureLabelOptions($resolver);

        $resolver->setAllowedTypes(
            'schedule_locked',
            'bool',
        );

        $resolver->setAllowedTypes(
            'company_editable',
            'bool',
        );
        $resolver->setAllowedTypes(
            'bound_body_id',
            [
                'int',
                'null',
            ],
        );
    }
}
