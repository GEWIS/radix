<?php

declare(strict_types=1);

namespace App\Command\Application;

use App\Command\HoldsRunLockTrait;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Override;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Throwable;

use function dirname;
use function fclose;
use function filemtime;
use function filesize;
use function fopen;
use function is_file;
use function is_resource;
use function sprintf;
use function stream_copy_to_stream;
use function strlen;
use function touch;
use function usort;

#[AsCommand(
    name: 'app:public-archive:sync',
    description: 'Mirror the remote public archive over WebDAV into data/public-archive/.',
)]
#[AsCronTask(
    expression: '7 * * * *',
    transports: 'cron',
)]
final class SyncPublicArchiveCommand extends Command
{
    use HoldsRunLockTrait;

    public function __construct(
        #[Target('publicArchiveStorage')]
        private readonly FilesystemOperator $publicArchiveStorage,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle(
            $input,
            $output,
        );

        return $this->runExclusively(
            $output,
            fn (): int => $this->doSync($io),
        );
    }

    private function doSync(SymfonyStyle $io): int
    {
        $localRoot = $this->projectDir . '/data/public-archive';
        $filesystem = new Filesystem();
        $filesystem->mkdir($localRoot);

        try {
            $stats = [
                'files' => 0,
                'bytes' => 0,
                'skipped' => 0,
                'removed' => 0,
            ];
            $this->sync(
                $filesystem,
                $localRoot,
                $stats,
            );
        } catch (Throwable $e) {
            $io->error('Public archive sync failed: ' . $e->getMessage());
            $this->logger->error(
                'Public archive sync failed.',
                ['exception' => $e],
            );

            return Command::FAILURE;
        }

        $summary = sprintf(
            'Downloaded %d file(s) (%d bytes), skipped %d unchanged, removed %d stale entries.',
            $stats['files'],
            $stats['bytes'],
            $stats['skipped'],
            $stats['removed'],
        );
        $io->success($summary);
        $this->logger->info($summary);

        return Command::SUCCESS;
    }

    /**
     * @param array{files: int, bytes: int, skipped: int, removed: int} $stats
     */
    private function sync(
        Filesystem $filesystem,
        string $localRoot,
        array &$stats,
    ): void {
        $remoteFiles = [];
        $remoteDirectories = ['' => true];

        // Reconciling instead of wiping keeps the previous copy when the listing fails and avoids downloading
        // unchanged files.
        foreach (
            $this->publicArchiveStorage->listContents(
                '',
                true,
            ) as $entry
        ) {
            $path = $entry->path();

            if ($entry->isDir()) {
                $remoteDirectories[$path] = true;
                $filesystem->mkdir($localRoot . '/' . $path);

                continue;
            }

            if (!$entry instanceof FileAttributes) {
                $this->logger->debug(
                    'Skipping non-file WebDAV entry.',
                    ['path' => $path],
                );

                continue;
            }

            $remoteFiles[$path] = $entry;
        }

        $this->removeStaleEntries(
            $filesystem,
            $localRoot,
            $remoteFiles,
            $remoteDirectories,
            $stats,
        );
        $this->downloadChangedFiles(
            $filesystem,
            $localRoot,
            $remoteFiles,
            $stats,
        );
    }

    /**
     * @param array<string, FileAttributes>                             $remoteFiles
     * @param array<string, true>                                       $remoteDirectories
     * @param array{files: int, bytes: int, skipped: int, removed: int} $stats
     */
    private function removeStaleEntries(
        Filesystem $filesystem,
        string $localRoot,
        array $remoteFiles,
        array $remoteDirectories,
        array &$stats,
    ): void {
        foreach ($this->localFiles($localRoot) as $path => $localPath) {
            if (isset($remoteFiles[$path])) {
                continue;
            }

            $filesystem->remove($localPath);
            $stats['removed']++;
        }

        $staleDirectories = [];
        foreach ($this->localDirectories($localRoot) as $path => $localPath) {
            if (isset($remoteDirectories[$path])) {
                continue;
            }

            $staleDirectories[] = $localPath;
        }

        // Deepest first, so a directory is empty when it is removed.
        usort(
            $staleDirectories,
            static fn (string $left, string $right): int => strlen($right) <=> strlen($left),
        );
        foreach ($staleDirectories as $localPath) {
            $filesystem->remove($localPath);
            $stats['removed']++;
        }
    }

    /**
     * @param array<string, FileAttributes>                             $remoteFiles
     * @param array{files: int, bytes: int, skipped: int, removed: int} $stats
     */
    private function downloadChangedFiles(
        Filesystem $filesystem,
        string $localRoot,
        array $remoteFiles,
        array &$stats,
    ): void {
        foreach ($remoteFiles as $path => $entry) {
            $localPath = $localRoot . '/' . $path;

            if (
                $this->isUnchanged(
                    $localPath,
                    $entry,
                )
            ) {
                $stats['skipped']++;

                continue;
            }

            $this->download(
                $filesystem,
                $path,
                $localPath,
                $entry,
                $stats,
            );
        }
    }

    private function isUnchanged(
        string $localPath,
        FileAttributes $remote,
    ): bool {
        if (!is_file($localPath)) {
            return false;
        }

        $size = filesize($localPath);
        $modified = filemtime($localPath);
        if (
            false === $size
            || false === $modified
        ) {
            return false;
        }

        $remoteSize = $remote->fileSize();
        $remoteModified = $remote->lastModified();
        if (
            null === $remoteSize
            && null === $remoteModified
        ) {
            return false;
        }

        if (
            null !== $remoteSize
            && $size !== $remoteSize
        ) {
            return false;
        }

        return null === $remoteModified || $modified === $remoteModified;
    }

    /**
     * @param array{files: int, bytes: int, skipped: int, removed: int} $stats
     */
    private function download(
        Filesystem $filesystem,
        string $path,
        string $localPath,
        FileAttributes $entry,
        array &$stats,
    ): void {
        $filesystem->mkdir(dirname($localPath));

        $remote = $this->publicArchiveStorage->readStream($path);
        if (!is_resource($remote)) {
            throw new RuntimeException(sprintf('Could not open remote file: %s', $path));
        }

        $local = fopen(
            $localPath,
            'wb',
        );
        if (false === $local) {
            fclose($remote);

            throw new RuntimeException(sprintf('Could not open local file: %s', $localPath));
        }

        try {
            $bytes = stream_copy_to_stream(
                $remote,
                $local,
            );
            if (false === $bytes) {
                throw new RuntimeException(sprintf('Could not copy remote file: %s', $path));
            }
        } finally {
            fclose($remote);
            fclose($local);
        }

        $modified = $entry->lastModified();
        if (
            null !== $modified
            && !touch(
                $localPath,
                $modified,
            )
        ) {
            throw new RuntimeException(sprintf('Could not set the modification time of: %s', $localPath));
        }

        $stats['files']++;
        $stats['bytes'] += $bytes;
    }

    /**
     * @return array<string, string>
     */
    private function localFiles(string $localRoot): array
    {
        $files = [];
        $finder = new Finder()
            ->files()
            ->in($localRoot)
            ->ignoreDotFiles(false);

        foreach ($finder as $file) {
            $path = $file->getRelativePathname();
            if ('.gitignore' === $path) {
                continue;
            }

            $files[$path] = $file->getPathname();
        }

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function localDirectories(string $localRoot): array
    {
        $directories = [];
        $finder = new Finder()
            ->directories()
            ->in($localRoot)
            ->ignoreDotFiles(false);

        foreach ($finder as $directory) {
            $directories[$directory->getRelativePathname()] = $directory->getPathname();
        }

        return $directories;
    }
}
