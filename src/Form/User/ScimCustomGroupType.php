<?php

declare(strict_types=1);

namespace App\Form\User;

use App\Entity\User\Group;
use App\Service\Scim\ScimGroupKey;
use App\Validator\User\ScimGroupName;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

use function is_array;
use function is_string;
use function mb_strlen;
use function mb_strtoupper;
use function mb_substr;
use function str_starts_with;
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
        // what the source correlates by: an association-wide new group is capitalized. A body's
        // prefix is fixed in the field's transformer, on creation and editing alike, so the
        // prefix cannot be edited away.
        $data = $options['data'] ?? null;
        $group = $data instanceof Group
            ? $data
            : null;
        $abbr = $group?->body?->abbr;
        $compose = null;
        if (
            null !== $group
            && null === $group->id
            && null === $abbr
        ) {
            $compose = static fn (string $name): string => mb_strtoupper(
                trim($name),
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

        if (null === $abbr) {
            return;
        }

        $prefix = ScimGroupKey::bodyPrefix($abbr);
        $builder->get('displayName')->addModelTransformer(
            new CallbackTransformer(
                static function (?string $value) use ($prefix): string {
                    $value ??= '';
                    if (
                        str_starts_with(
                            mb_strtoupper($value),
                            mb_strtoupper($prefix),
                        )
                    ) {
                        return mb_substr(
                            $value,
                            mb_strlen($prefix),
                        );
                    }

                    return $value;
                },
                static fn (?string $value): string => null === $value || '' === trim($value)
                    ? ''
                    : ScimGroupKey::customDisplayName(
                        $abbr,
                        $value,
                    ),
            ),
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
