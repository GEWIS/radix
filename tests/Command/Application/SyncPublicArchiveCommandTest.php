<?php

declare(strict_types=1);

namespace App\Tests\Command\Application;

use App\Command\Application\SyncPublicArchiveCommand;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * A stale path that remains, a removed .gitignore, or an unchanged file that is downloaded again is not visible
 * through the archive browser, so the test checks the mirror directly.
 */
#[CoversClass(SyncPublicArchiveCommand::class)]
final class SyncPublicArchiveCommandTest extends TestCase
{
    private ?string $projectDir = null;

    protected function tearDown(): void
    {
        if (null === $this->projectDir) {
            return;
        }

        new Filesystem()->remove($this->projectDir);
        $this->projectDir = null;
    }

    public function testDownloadsEveryFileAndRemovesStaleEntries(): void
    {
        $localRoot = $this->localRoot();
        mkdir(
            $localRoot . '/old',
            0777,
            true,
        );
        file_put_contents(
            $localRoot . '/.gitignore',
            "*\n!.gitignore\n",
        );
        file_put_contents(
            $localRoot . '/stale.txt',
            'stale',
        );
        file_put_contents(
            $localRoot . '/old/old.txt',
            'old',
        );

        $remote = new Flysystem(new InMemoryFilesystemAdapter());
        $remote->write(
            'Policies & Regulations/Activity Policy/activity-policy-latest.pdf',
            '%PDF-1.7',
        );
        $remote->write(
            'readme.txt',
            'hello',
        );

        $tester = new CommandTester($this->command($remote));

        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );

        self::assertSame(
            '%PDF-1.7',
            file_get_contents($localRoot . '/Policies & Regulations/Activity Policy/activity-policy-latest.pdf'),
        );
        self::assertSame(
            'hello',
            file_get_contents($localRoot . '/readme.txt'),
        );
        self::assertFileDoesNotExist($localRoot . '/stale.txt');
        self::assertDirectoryDoesNotExist($localRoot . '/old');
        self::assertSame(
            "*\n!.gitignore\n",
            file_get_contents($localRoot . '/.gitignore'),
            'The archive contents stay out of git through this file, so a run must not delete it.',
        );
        self::assertStringContainsString(
            'Downloaded 2 file(s) (13 bytes), skipped 0 unchanged, removed 3 stale',
            $tester->getDisplay(),
        );
    }

    public function testSkipsUnchangedFilesAndDownloadsOnlyChangedOnes(): void
    {
        mkdir(
            $this->localRoot(),
            0777,
            true,
        );

        $remote = new Flysystem(new InMemoryFilesystemAdapter());
        $remote->write(
            'readme.txt',
            'hello',
        );
        $remote->write(
            'unchanged.txt',
            'world',
        );

        $tester = new CommandTester($this->command($remote));
        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );

        $tester = new CommandTester($this->command($remote));
        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );
        self::assertStringContainsString(
            'Downloaded 0 file(s) (0 bytes), skipped 2 unchanged, removed 0 stale',
            $tester->getDisplay(),
        );

        $remote->write(
            'readme.txt',
            'hello there',
        );

        $tester = new CommandTester($this->command($remote));
        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );
        self::assertStringContainsString(
            'Downloaded 1 file(s) (11 bytes), skipped 1 unchanged, removed 0 stale',
            $tester->getDisplay(),
        );
        self::assertSame(
            'hello there',
            file_get_contents($this->localRoot() . '/readme.txt'),
        );
    }

    public function testAWebDAVFailureIsReportedAndLeavesTheLocalCopyInPlace(): void
    {
        mkdir(
            $this->localRoot(),
            0777,
            true,
        );
        file_put_contents(
            $this->localRoot() . '/keep.txt',
            'keep',
        );

        $remote = self::createStub(FilesystemOperator::class);
        $remote->method('listContents')->willThrowException(new RuntimeException('connection refused'));

        $tester = new CommandTester($this->command($remote));

        self::assertSame(
            Command::FAILURE,
            $tester->execute([]),
        );
        self::assertStringContainsString(
            'Public archive sync failed: connection refused',
            $tester->getDisplay(),
        );
        self::assertSame(
            'keep',
            file_get_contents($this->localRoot() . '/keep.txt'),
        );
    }

    private function command(FilesystemOperator $remote): SyncPublicArchiveCommand
    {
        $command = new SyncPublicArchiveCommand(
            $remote,
            $this->projectDirectory(),
            new NullLogger(),
        );
        $command->setRunLockFactory(new LockFactory(new InMemoryStore()));

        return $command;
    }

    private function localRoot(): string
    {
        return $this->projectDirectory() . '/data/public-archive';
    }

    private function projectDirectory(): string
    {
        return $this->projectDir ??= sys_get_temp_dir() . '/radix-public-archive-' . bin2hex(random_bytes(8));
    }
}
