<?php

declare(strict_types=1);

namespace App\Form\User;

use App\Entity\User\Group;
use App\Service\Scim\ScimGroupKey;
use App\Validator\User\ScimGroupName;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

use function is_array;
use function is_string;
use function mb_strtoupper;
use function Symfony\Component\Translation\t;
use function trim;

/**
 * The name of a custom SCIM group: what the sync pushes under and what the source correlates
 * groups by. The membership is managed on the group's own page, not here.
 *
 * @extends AbstractType<Group>
 */
class ScimCustomGroupType extends AbstractType
{
    /**
     * @param array<string, mixed> $options
     */
    #[Override]
    public function buildForm(
        FormBuilderInterface $builder,
        array $options,
    ): void {
        // The name the sync pushes under is composed before validation, so the name checks see
        // what the source will correlate by: a body's custom group carries the body's prefix, an
        // association-wide one is carried in capitals. An existing group is edited by its full
        // name.
        $data = $options['data'] ?? null;
        $group = $data instanceof Group
            ? $data
            : null;
        $compose = null;
        if (
            null !== $group
            && null === $group->id
        ) {
            $abbr = $group->body?->abbr;
            $compose = null === $abbr
                ? static fn (string $name): string => mb_strtoupper(
                    trim($name),
                )
                : static fn (string $name): string => ScimGroupKey::customDisplayName(
                    $abbr,
                    $name,
                );
        }

        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            static function (FormEvent $event) use ($compose): void {
                if (null === $compose) {
                    return;
                }

                $data = $event->getData();
                if (
                    !is_array($data)
                    || !isset($data['displayName'])
                    || !is_string($data['displayName'])
                    || '' === trim($data['displayName'])
                ) {
                    return;
                }

                $data['displayName'] = $compose($data['displayName']);
                $event->setData($data);
            },
        );

        $builder->add(
            'displayName',
            TextType::class,
            [
                'label' => t('Name'),
                // An empty submission maps to the empty string, not to null: the property is a
                // non-nullable string, and NotBlank is what refuses the empty name.
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Length(max: 255),
                    new ScimGroupName(),
                ],
            ],
        );
    }

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Group::class,
        ]);
    }
}
