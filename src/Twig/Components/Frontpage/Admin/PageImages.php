<?php

declare(strict_types=1);

namespace App\Twig\Components\Frontpage\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Service\Frontpage\PageImageStore;
use App\Twig\Components\Application\AbstractContentImages;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * Everything uploaded for one page, listed for the browser in the editor. Live, because the form around it is
 * usually half filled in and must survive a thumbnail being removed.
 */
#[AsLiveComponent(
    name: 'Frontpage:Admin:PageImages',
    template: 'components/Frontpage/Admin/PageImages.html.twig',
)]
#[IsGranted(UserRoles::Board->value)]
final class PageImages extends AbstractContentImages
{
    public function __construct(
        PageImageStore $pageImageStore,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct(
            $pageImageStore,
        );
    }

    /** The #[IsGranted] attribute above gates every request to this component; no rule lies beyond the role. */
    #[Override]
    protected function assertAccess(
        ?int $owner,
    ): void {
    }

    #[Override]
    protected function foreignImageMessage(): string
    {
        return $this->translator->trans(
            'That image is not one of this page\'s own and was left alone.',
        );
    }
}
