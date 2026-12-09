<?php

declare(strict_types=1);

namespace App\Twig\Components\Career;

use App\Entity\User\CompanyUser;
use App\Entity\User\Enums\UserRoles;
use App\Service\Career\CompanyContentImageStore;
use App\Twig\Components\Application\AbstractContentImages;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * Everything uploaded for one company's descriptions, listed for the browser in the editor. Live, because the form
 * around it is usually half filled in and must survive a thumbnail being removed.
 *
 * Rendered from the board's screens and from a company's own. A representative only ever reaches their own company's
 * images: {@see self::assertAccess()} checks that at mount, and the checksummed scope enforces it on every request
 * after.
 */
#[AsLiveComponent(
    name: 'Career:ContentImages',
    template: 'components/Career/ContentImages.html.twig',
)]
final class ContentImages extends AbstractContentImages
{
    public function __construct(
        CompanyContentImageStore $contentImageStore,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct(
            $contentImageStore,
        );
    }

    /**
     * The board edits every company; a representative only their own. A company being created has no representative
     * yet, so only the board reaches that form.
     */
    #[Override]
    protected function assertAccess(
        ?int $owner,
    ): void {
        if ($this->security->isGranted(UserRoles::CompanyAdmin->value)) {
            return;
        }

        $user = $this->security->getUser();

        if (
            null === $owner
            || !$user instanceof CompanyUser
            || $user->company->id !== $owner
        ) {
            throw new AccessDeniedException('You are not allowed to look at these images.');
        }
    }

    #[Override]
    protected function foreignImageMessage(): string
    {
        return $this->translator->trans(
            'That image is not one of this company\'s own and was left alone.',
        );
    }
}
