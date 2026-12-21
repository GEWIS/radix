<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The confirmation modal a page shares with its triggers: the `confirm-modal` controller copies title, message and
 * label from the trigger that opened it. The id is fixed because every trigger points at `#confirm-modal`.
 */
#[AsTwigComponent(
    name: 'Application:ConfirmModal',
    template: 'components/Application/ConfirmModal.html.twig',
)]
final class ConfirmModal
{
}
