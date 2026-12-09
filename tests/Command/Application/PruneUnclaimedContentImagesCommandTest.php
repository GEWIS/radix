<?php

declare(strict_types=1);

namespace App\Tests\Command\Application;

use App\Command\Application\PruneUnclaimedContentImagesCommand;
use App\Service\Application\FileStorage;
use App\Service\Application\ImageManagerProvider;
use App\Service\Application\VariantGenerator;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Frontpage\PageImageStore;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function mkdir;
use function preg_replace;
use function strtotime;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function unlink;

/**
 * An image from a create form that was never finished has no owner and only the directory as a record. Anything
 * older than a day is removed, and the command reports the count across both owners of the browser.
 */
#[CoversClass(PruneUnclaimedContentImagesCommand::class)]
final class PruneUnclaimedContentImagesCommandTest extends TestCase
{
    private const string RUN = 'a1b2c3d4e5f60718';

    private ?string $directory = null;

    #[Override]
    protected function tearDown(): void
    {
        if (null === $this->directory) {
            return;
        }

        new SymfonyFilesystem()->remove($this->directory);
        $this->directory = null;
    }

    public function testAnAbandonedUploadIsThrownAwayAndCounted(): void
    {
        $storage = $this->storage();

        $pageAbandoned = 'pages/images/pending/' . self::RUN . '/0.png';
        $careerAbandoned = 'career/pending/' . self::RUN . '/content/1.png';
        $fresh = 'career/pending/' . self::RUN . '/content/2.png';
        foreach (
            [
                $pageAbandoned,
                $careerAbandoned,
                $fresh,
            ] as $path
        ) {
            $storage->write(
                $path,
                'png',
            );
        }

        // The sweep reads the adapter's modification time, so the abandoned uploads are aged on disk.
        $this->age(
            $pageAbandoned,
            '-2 days',
        );
        $this->age(
            $careerAbandoned,
            '-2 days',
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Threw away 2 image(s) uploaded for pages or companies that were never created.');

        $tester = new CommandTester($this->command(
            $storage,
            $logger,
        ));

        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );

        self::assertFalse(
            $storage->exists($pageAbandoned),
            'An image nobody claimed must not stay in storage for good.',
        );
        self::assertFalse(
            $storage->exists($careerAbandoned),
            'An image nobody claimed must not stay in storage for good.',
        );
        self::assertTrue(
            $storage->exists($fresh),
            'A form that is still open is within the day the sweep allows.',
        );
        self::assertStringContainsString(
            'Threw away 2 image(s) uploaded for pages or companies that were never created.',
            // SymfonyStyle wraps the line to the terminal width, so runs of whitespace are collapsed before matching.
            (string) preg_replace(
                '/\s+/',
                ' ',
                $tester->getDisplay(),
            ),
        );
    }

    public function testNothingIsPrunedWhenEverythingIsRecent(): void
    {
        $storage = $this->storage();
        $recent = 'pages/images/pending/' . self::RUN . '/0.png';
        $storage->write(
            $recent,
            'png',
        );

        $tester = new CommandTester(
            $this->command(
                $storage,
                self::createStub(LoggerInterface::class),
            ),
        );

        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );

        self::assertTrue($storage->exists($recent));
        self::assertStringContainsString(
            'Threw away 0 image(s)',
            $tester->getDisplay(),
        );
    }

    private function command(
        FileStorage $storage,
        LoggerInterface $logger,
    ): PruneUnclaimedContentImagesCommand {
        $messageBus = self::createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(
            static fn (object $message): Envelope => new Envelope($message),
        );

        $generator = new VariantGenerator(
            $storage,
            new ImageManagerProvider(),
        );

        return new PruneUnclaimedContentImagesCommand(
            new PageImageStore(
                $storage,
                $generator,
                $messageBus,
                new ArrayAdapter(),
            ),
            new CompanyContentImageStore(
                $storage,
                $generator,
                $messageBus,
                new ArrayAdapter(),
            ),
            $logger,
        );
    }

    /**
     * A storage on the real filesystem, because the sweep ages files by modification time and an in-memory adapter
     * returns now for every file.
     */
    private function storage(): FileStorage
    {
        $directory = (string) tempnam(
            sys_get_temp_dir(),
            'radix-content-images-',
        );
        unlink($directory);
        mkdir($directory);
        $this->directory = $directory;

        return new FileStorage(new Filesystem(new LocalFilesystemAdapter($directory)));
    }

    private function age(
        string $path,
        string $modifier,
    ): void {
        self::assertNotNull($this->directory);
        touch(
            $this->directory . '/' . $path,
            (int) strtotime($modifier),
        );
    }
}
