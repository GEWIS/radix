<?php

declare(strict_types=1);

namespace App\Form\Application;

use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;

use function Symfony\Component\Translation\t;

/**
 * The `languageDutch` / `languageEnglish` toggles of a form whose localised fields are gated by them. The toggles
 * are read by the `localised-fields` Stimulus controller, which disables the variants of a language that is off,
 * and {@see RequiresEnabledLanguagesTrait} checks them server-side.
 */
trait BuildsLanguageTogglesTrait
{
    /**
     * @param FormBuilderInterface<mixed> $builder
     * @param bool                        $mapped  false when the form's data has no language columns and the
     *                                             toggles only control the client-side disabling, as they do for a
     *                                             package: a package is a choice, not content.
     */
    protected function addLanguageToggles(
        FormBuilderInterface $builder,
        bool $mapped = true,
    ): void {
        $builder
            ->add(
                'languageDutch',
                CheckboxType::class,
                [
                    'label' => t('Dutch'),
                    'required' => false,
                    'mapped' => $mapped,
                ],
            )
            ->add(
                'languageEnglish',
                CheckboxType::class,
                [
                    'label' => t('English'),
                    'required' => false,
                    'mapped' => $mapped,
                ],
            );
    }
}
