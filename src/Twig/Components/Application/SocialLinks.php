<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Entity\Application\AbstractSocialLink;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The places a body or a company can be followed, as a list of handles with their platform icon, or as icons only
 * with `inline` for a card footer where there is no room to spell them out.
 */
#[AsTwigComponent(
    name: 'Application:SocialLinks',
    template: 'components/Application/SocialLinks.html.twig',
)]
final class SocialLinks
{
    /** @var iterable<AbstractSocialLink> */
    public iterable $links;

    public bool $inline = false;
}
