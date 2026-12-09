<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Application;

use App\Entity\Application\Enums\ImageVariant;
use App\Entity\Application\Enums\StorageNamespace;
use App\Message\Application\ProcessContentImageMessage;
use App\MessageHandler\Application\ProcessContentImageHandler;
use App\Service\Application\FileStorage;
use App\Service\Application\ImageManagerProvider;
use App\Service\Application\VariantGenerator;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Frontpage\PageImageStore;
use ArrayObject;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function dirname;
use function json_decode;

use const JSON_THROW_ON_ERROR;

final class ProcessContentImageHandlerTest extends TestCase
{
    public function testItRendersTheSizesAndSaysTheImageIsReady(): void
    {
        [
            $handler,
            $store,
            $storage,
            $generator,
            $published,
        ] = $this->handler();

        $path = $store->store(
            $this->fixture(),
            '4',
        )->path;
        self::assertTrue($store->isPending($path));

        $handler(
            new ProcessContentImageMessage(
                $path,
                '4',
                StorageNamespace::PageImage,
            ),
        );

        self::assertTrue($storage->exists($generator->cachePath(
            $path,
            ImageVariant::W320,
        )));
        self::assertFalse($store->isPending($path));

        self::assertCount(
            1,
            $published,
        );

        $update = $published[0];
        self::assertInstanceOf(
            Update::class,
            $update,
        );
        self::assertSame(
            'frontpage/page-images/4',
            $update->getTopics()[0],
        );

        $payload = json_decode(
            $update->getData(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            'ready',
            $payload['status'],
        );
        self::assertSame(
            $path,
            $payload['path'],
        );
    }

    public function testItReportsOnTheTopicOfTheNamespaceItWasFiledUnder(): void
    {
        [
            $handler,,,,
            $published,
        ] = $this->handler();

        $handler(
            new ProcessContentImageMessage(
                'career/pending/a1b2c3d4e5f60718/content/nowhere.jpg',
                'pending/a1b2c3d4e5f60718',
                StorageNamespace::CompanyContentImage,
            ),
        );

        self::assertCount(
            1,
            $published,
        );
        $update = $published[0];
        self::assertInstanceOf(
            Update::class,
            $update,
        );
        self::assertSame(
            'career/content-images/pending/a1b2c3d4e5f60718',
            $update->getTopics()[0],
        );
    }

    public function testAnImageThatCannotBeRenderedIsNeitherSettledNorReported(): void
    {
        [
            $handler,
            $store,
            $storage,,
            $published,
        ] = $this->handler();

        $stored = $store->store(
            $this->fixture(),
            '4',
        );
        // Overwrite the stored original with bytes that cannot be decoded, so the render fails.
        $storage->write(
            $stored->path,
            'not an image',
        );

        $propagated = false;
        try {
            $handler(
                new ProcessContentImageMessage(
                    $stored->path,
                    '4',
                    StorageNamespace::PageImage,
                ),
            );
        } catch (Throwable) {
            $propagated = true;
        }

        self::assertTrue(
            $propagated,
            'A render that cannot happen must let the exception propagate, so the message is recorded as failed.',
        );
        self::assertTrue(
            $store->isPending($stored->path),
            'The marker must stay up while the sizes are missing.',
        );
        self::assertCount(
            0,
            $published,
            'An image whose sizes are missing must not be reported ready.',
        );
    }

    /**
     * @return array{
     *     ProcessContentImageHandler,
     *     PageImageStore,
     *     FileStorage,
     *     VariantGenerator,
     *     ArrayObject<int, Update>,
     * }
     */
    private function handler(): array
    {
        $storage = new FileStorage(new Filesystem(new InMemoryFilesystemAdapter()));
        $generator = new VariantGenerator(
            $storage,
            new ImageManagerProvider(),
        );

        $messageBus = self::createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(
            static fn (object $message): Envelope => new Envelope($message),
        );

        $store = new PageImageStore(
            $storage,
            $generator,
            $messageBus,
            new ArrayAdapter(),
        );

        // An object, so a publish made after this method returns is still seen by the caller.
        /** @var ArrayObject<int, Update> $published */
        $published = new ArrayObject();
        $hub = self::createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(
            static function (Update $update) use ($published): string {
                $published[] = $update;

                return 'published';
            },
        );

        return [
            new ProcessContentImageHandler(
                $generator,
                $store,
                new CompanyContentImageStore(
                    $storage,
                    $generator,
                    $messageBus,
                    new ArrayAdapter(),
                ),
                $hub,
            ),
            $store,
            $storage,
            $generator,
            $published,
        ];
    }

    private function fixture(): string
    {
        return dirname(
            __DIR__,
            2,
        ) . '/Resources/images/gala-dinner-1.jpg';
    }
}
