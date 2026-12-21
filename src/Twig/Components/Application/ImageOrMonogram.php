<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The logo or monogram of a subject: an image when `path` is set, otherwise a monogram of the first letter of
 * `name`. Pass `alt` where the image is the only thing naming its subject.
 */
#[AsTwigComponent(
    name: 'Application:ImageOrMonogram',
    template: 'components/Application/ImageOrMonogram.html.twig',
)]
final class ImageOrMonogram
{
    public ?string $path = null;

    public string $name;

    public string $alt = '';

    public string $variant = 'w320';

    public string $baseClass;

    public string $class = '';
}
