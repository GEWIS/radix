<?php

declare(strict_types=1);

namespace App\Form\Register;

use App\Entity\Register\ListmonkMailingList;
use App\Entity\Register\MailingList;
use Override;
use ReflectionProperty;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

use function sprintf;
use function Symfony\Component\Translation\t;

/**
 * Form to create and edit a mailing list.
 *
 * Which Listmonk lists may be picked is decided by the caller (a list that is already bound to another
 * mailing list must not be offered again) and passed in through the `listmonk_lists` option.
 */
class MailingListType extends AbstractType
{
    /**
     * @param array<string, mixed> $options
     */
    #[Override]
    public function buildForm(
        FormBuilderInterface $builder,
        array $options,
    ): void {
        $builder->add(
            'name',
            TextType::class,
            [
                'label' => t('Name'),
                'required' => true,
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Length(
                        min: 2,
                        max: 64,
                    ),
                ],
            ],
        );

        $builder->add(
            'nl_description',
            TextareaType::class,
            [
                'label' => t('Dutch Description'),
                'required' => true,
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Length(min: 10),
                ],
            ],
        );

        $builder->add(
            'en_description',
            TextareaType::class,
            [
                'label' => t('English Description'),
                'required' => true,
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Length(min: 10),
                ],
            ],
        );

        $builder->add(
            'onForm',
            CheckboxType::class,
            [
                'label' => t('On Form'),
                'required' => false,
            ],
        );

        $builder->add(
            'defaultSub',
            CheckboxType::class,
            [
                'label' => t('Auto-subscription'),
                'required' => false,
            ],
        );

        $builder->add(
            'listmonkList',
            EntityType::class,
            [
                'label' => t('Listmonk Mailing List'),
                'class' => ListmonkMailingList::class,
                'choices' => $options['listmonk_lists'],
                'choice_label' => static function (ListmonkMailingList $listmonkList): string {
                    return sprintf(
                        '%s (%s)',
                        $listmonkList->name,
                        $listmonkList->listmonkId,
                    );
                },
                'placeholder' => t('Choose a mailing list'),
                'required' => false,
            ],
        );

        $builder->add(
            'submit',
            SubmitType::class,
            ['label' => t('Add Mailing List')],
        );

        // A list that does not exist yet is shown on the join form unless that is unchecked. The entity has no
        // default for this, so it is applied here before the checkbox reads its value.
        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            static function (FormEvent $event): void {
                $list = $event->getData();

                if (
                    !$list instanceof MailingList
                    || new ReflectionProperty(MailingList::class, 'onForm')->isInitialized($list)
                ) {
                    return;
                }

                $list->onForm = true;
            },
        );
    }

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MailingList::class,
            'listmonk_lists' => [],
        ]);

        $resolver->setAllowedTypes(
            'listmonk_lists',
            ListmonkMailingList::class . '[]',
        );
    }
}
