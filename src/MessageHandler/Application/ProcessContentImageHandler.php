<?php

declare(strict_types=1);

namespace App\MessageHandler\Application;

use App\Entity\Application\Enums\StorageNamespace;
use App\Message\Application\ProcessContentImageMessage;
use App\Service\Application\VariantGenerator;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Frontpage\PageImageStore;
use LogicException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Settles and reports an image only once its sizes exist. A render that fails lets the exception propagate, so the
 * message is recorded as failed and the pending marker stays in place, and the thumbnail keeps showing as preparing
 * rather than as placeable and broken.
 */
#[AsMessageHandler]
class ProcessContentImageHandler
{
    public function __construct(
        private readonly VariantGenerator $variantGenerator,
        private readonly PageImageStore $pageImageStore,
        private readonly CompanyContentImageStore $companyContentImageStore,
        private readonly HubInterface $hub,
    ) {
    }

    public function __invoke(
        ProcessContentImageMessage $message,
    ): void {
        $path = $message->getSourcePath();
        $store = match ($message->getNamespace()) {
            StorageNamespace::PageImage => $this->pageImageStore,
            StorageNamespace::CompanyContentImage => $this->companyContentImageStore,
            // Only these two stores file images through this message; a third namespace reaching here is a wiring
            // error, and settling the wrong store would leave the image pending until its marker expired.
            default => throw new LogicException(sprintf(
                'No content-image store handles the "%s" namespace.',
                $message->getNamespace()->value,
            )),
        };

        $this->variantGenerator->generate(
            $path,
            $store->imageProfile(),
        );

        $store->settle($path);

        $this->hub->publish(
            new Update(
                $store->topic(
                    $message->getScope(),
                ),
                json_encode(
                    [
                        'status' => 'ready',
                        'path' => $path,
                    ],
                    JSON_THROW_ON_ERROR,
                ),
                private: true,
            ),
        );
    }
}
