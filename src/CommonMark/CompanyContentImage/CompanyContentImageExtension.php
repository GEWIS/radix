<?php

declare(strict_types=1);

namespace App\CommonMark\CompanyContentImage;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\ExtensionInterface;
use Override;

/**
 * Renders the images of one company's description, scoped to that company: an image becomes an `<img>` when its URL
 * points at that company's own uploads through the image pipeline, and stays literal source text otherwise.
 * Registered on the converters that render company and vacancy descriptions, one per company, so an image of one
 * company can never be shown in another's.
 */
final readonly class CompanyContentImageExtension implements ExtensionInterface
{
    public function __construct(
        private readonly int $companyId,
    ) {
    }

    #[Override]
    public function register(
        EnvironmentBuilderInterface $environment,
    ): void {
        $environment->addRenderer(
            Image::class,
            new CompanyContentImageRenderer(
                $this->companyId,
            ),
            10,
        );
    }
}
