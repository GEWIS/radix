<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\Register\Enums\CheckoutSessionStates;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The coloured badge for a checkout session's state. The tone is keyed on the case name rather than the value, which
 * is an integer and says nothing on its own.
 *
 * <twig:Register:CheckoutBadge :state="checkoutSession.state" />
 */
#[AsTwigComponent(
    name: 'Register:CheckoutBadge',
    template: 'components/Register/CheckoutBadge.html.twig',
)]
final class CheckoutBadge
{
    public CheckoutSessionStates $state;
}
