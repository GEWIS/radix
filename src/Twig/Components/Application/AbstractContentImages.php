<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Service\Application\AbstractContentImageStore;
use App\ViewModel\Application\ContentImage;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The image listing inside a description editor's browser: everything one owner has uploaded, and the removal of
 * one of them. Both description domains file uploads through the same store under the same scope rules, so the
 * listing is one as well: the scope settles on mount and is checksummed from there, so it cannot be pointed at
 * another owner's images, and a removal names a path inside that scope.
 *
 * `#[AsLiveComponent]`, `#[IsGranted]` and the template stay on the concrete
 * component, and so do the two things that differ between the domains: who may
 * look at the images ({@see self::assertAccess()}) and the message returned for
 * a refused removal ({@see self::foreignImageMessage()}).
 */
abstract class AbstractContentImages
{
    use DefaultActionTrait;

    /** Settled on mount and checksummed from there, so it cannot be pointed at another owner's images. */
    #[LiveProp]
    public ?string $scope = null;

    public ?string $feedback = null;

    public function __construct(
        protected readonly AbstractContentImageStore $contentImageStore,
    ) {
    }

    public function mount(
        ?int $owner = null,
        ?string $flowRun = null,
    ): void {
        $this->assertAccess(
            $owner,
        );

        $this->scope = $this->contentImageStore->scope(
            $owner,
            $flowRun,
        );
    }

    public function getTopic(): ?string
    {
        if (null === $this->scope) {
            return null;
        }

        return $this->contentImageStore->topic(
            $this->scope,
        );
    }

    /**
     * @return list<ContentImage>
     */
    public function getImages(): array
    {
        if (null === $this->scope) {
            return [];
        }

        return $this->contentImageStore->list(
            $this->scope,
        );
    }

    #[LiveAction]
    public function remove(
        #[LiveArg]
        string $path,
    ): void {
        if (null === $this->scope) {
            return;
        }

        if (
            $this->contentImageStore->remove(
                $this->scope,
                $path,
            )
        ) {
            return;
        }

        $this->feedback = $this->foreignImageMessage();
    }

    /** Whether the signed-in user may browse this owner's images; refuses when they may not. */
    abstract protected function assertAccess(
        ?int $owner,
    ): void;

    /** The message returned for a removal whose path is not one of this owner's images, translated. */
    abstract protected function foreignImageMessage(): string;
}
