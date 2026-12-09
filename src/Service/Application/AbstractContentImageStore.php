<?php

declare(strict_types=1);

namespace App\Service\Application;

use App\Entity\Application\Enums\ImageProfile;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Application\LocalisedText;
use App\Message\Application\ProcessContentImageMessage;
use App\ViewModel\Application\ContentImage;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_pop;
use function array_unique;
use function basename;
use function explode;
use function hash;
use function implode;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strval;
use function substr;
use function usort;

/**
 * Images that editors place in the content they write (a custom page or a company's description) are filed under
 * the owner that shows them, and while that owner is still being created, under the run of the creation flow, until
 * the claim moves them under the owner. The directory is the whole record of the images; there is no table, which is
 * what lets the browser still offer an image the content no longer shows.
 *
 * A subclass declares the namespace, the Mercure topic prefix and the sizes to render.
 */
abstract readonly class AbstractContentImageStore
{
    /** Where an owner that has no id yet files its uploads; an owner id cannot collide, since ids are numbers. */
    protected const string PENDING = 'pending';

    /** After this an image is taken to be finished, so a worker that died cannot block it for good. */
    protected const int PENDING_TTL = 900;

    private const string RUN_PATTERN = '/\A[0-9a-f]{16}\z/';

    public function __construct(
        protected FileStorage $fileStorage,
        protected VariantGenerator $variantGenerator,
        protected MessageBusInterface $messageBus,
        #[Autowire(service: 'cache.app')]
        protected CacheItemPoolInterface $cache,
    ) {
    }

    /** The sizes the pipeline renders for this store's images. */
    abstract public function imageProfile(): ImageProfile;

    abstract protected function namespace(): StorageNamespace;

    /** The Mercure topic a browser of one owner listens on; the scope is appended to it. */
    abstract protected function topicPrefix(): string;

    /** The directory that contains every run of an unfinished creation. */
    abstract protected function pendingDirectory(): string;

    /** The run directory a stored file was filed under. */
    abstract protected function runDirectory(
        string $path,
    ): string;

    public function topic(
        string $scope,
    ): string {
        return sprintf(
            '%s/%s',
            $this->topicPrefix(),
            $scope,
        );
    }

    /**
     * The topic a browser of one owner listens on, or null when there is nowhere for an image to go, so the
     * browser listens to nothing rather than to everything.
     */
    public function topicFor(
        ?int $ownerId,
        ?string $flowRun,
    ): ?string {
        $scope = $this->scope(
            $ownerId,
            $flowRun,
        );

        return null === $scope
            ? null
            : $this->topic(
                $scope,
            );
    }

    public function isPending(
        string $path,
    ): bool {
        return $this->cache->getItem(
            $this->pendingKey(
                $path,
            ),
        )->isHit();
    }

    public function settle(
        string $path,
    ): void {
        $this->cache->deleteItem(
            $this->pendingKey(
                $path,
            ),
        );
    }

    /** Null when there is nothing to file an image under; the scope ends up in a path, so a caller has to refuse. */
    public function scope(
        ?int $id,
        ?string $flowRun,
    ): ?string {
        // An owner that is still being created has no id, and an empty scope is not an owner's directory at all.
        if (null !== $id) {
            return strval($id);
        }

        if (
            null === $flowRun
            || 1 !== preg_match(
                self::RUN_PATTERN,
                $flowRun,
            )
        ) {
            return null;
        }

        return sprintf(
            '%s/%s',
            self::PENDING,
            $flowRun,
        );
    }

    public function store(
        string $localPath,
        string $scope,
    ): StoredFile {
        $stored = $this->fileStorage->store(
            $this->namespace(),
            $localPath,
            $scope,
        );

        $this->process(
            $stored->path,
            $scope,
        );

        return $stored;
    }

    /**
     * @return list<ContentImage>
     */
    public function list(
        string $scope,
    ): array {
        $images = [];

        foreach ($this->fileStorage->listFiles($this->directory($scope)) as $path) {
            $images[] = new ContentImage(
                $path,
                new DateTimeImmutable()->setTimestamp($this->fileStorage->lastModified($path)),
                !$this->isPending($path),
            );
        }

        usort(
            $images,
            static fn (ContentImage $a, ContentImage $b): int => $b->uploadedAt <=> $a->uploadedAt,
        );

        return $images;
    }

    /**
     * Moves everything a creation run filed under the pending directory into the directory of the owner that
     * claimed it, and points the text at the moved files. The owner's row is committed before the claim, so the
     * id names a directory that exists. Returns whether anything moved, so the caller knows to flush.
     */
    public function claim(
        ?int $ownerId,
        string $flowRun,
        LocalisedText $text,
    ): bool {
        $pending = $this->scope(
            null,
            $flowRun,
        );
        $claimed = $this->scope(
            $ownerId,
            null,
        );

        if (
            null === $pending
            || null === $claimed
            || !$this->movePending(
                $pending,
                $claimed,
            )
        ) {
            return false;
        }

        $text->updateValues(
            $this->rewrite(
                $text->getValueEN(),
                $this->directory(
                    $pending,
                ),
                $this->directory(
                    $claimed,
                ),
            ),
            $this->rewrite(
                $text->getValueNL(),
                $this->directory(
                    $pending,
                ),
                $this->directory(
                    $claimed,
                ),
            ),
        );

        return true;
    }

    /**
     * Moves everything a creation run filed under the pending directory into the directory of the scope that claimed
     * it, and re-renders the moved images under their new paths. Returns whether anything moved, so the caller knows
     * to flush and to rewrite whatever pointed at the old paths.
     */
    public function movePending(
        string $pendingScope,
        string $claimedScope,
    ): bool {
        $from = $this->directory($pendingScope);
        $paths = $this->fileStorage->listFiles($from);

        if ([] === $paths) {
            return false;
        }

        $to = $this->directory($claimedScope);

        foreach ($paths as $path) {
            $destination = sprintf(
                '%s/%s',
                $to,
                basename($path),
            );

            $this->fileStorage->move(
                $path,
                $destination,
            );
            // Variants are keyed by the source path, so the ones under the old path are of no further use.
            $this->variantGenerator->purge($path);
            $this->settle($path);
            $this->process(
                $destination,
                $claimedScope,
            );
        }

        $this->deletePendingArea($from);

        return true;
    }

    /** The path arrives as an unsigned argument, so it is checked against the directory of the scope. */
    public function remove(
        string $scope,
        string $path,
    ): bool {
        $prefix = $this->directory($scope) . '/';

        if (
            !str_starts_with(
                $path,
                $prefix,
            )
        ) {
            return false;
        }

        $name = substr(
            $path,
            strlen(
                $prefix,
            ),
        );
        if (
            '' === $name
            || str_contains(
                $name,
                '/',
            )
        ) {
            return false;
        }

        if (!$this->fileStorage->remove($path)) {
            return false;
        }

        $this->variantGenerator->purge($path);
        $this->settle($path);

        return true;
    }

    /** Returns how many files were deleted. */
    public function prune(
        DateTimeImmutable $before,
    ): int {
        $pruned = 0;
        $runs = [];

        foreach (
            $this->fileStorage->listFiles(
                $this->pendingDirectory(),
                true,
            ) as $path
        ) {
            if ($this->fileStorage->lastModified($path) >= $before->getTimestamp()) {
                continue;
            }

            $this->fileStorage->delete($path);
            $this->variantGenerator->purge($path);
            $this->settle($path);
            $runs[] = $this->runDirectory($path);
            ++$pruned;
        }

        // A run key is minted per arrival at the form, so an emptied run directory is never written to again.
        foreach (array_unique($runs) as $run) {
            if (
                [] !== $this->fileStorage->listFiles(
                    $run,
                    true,
                )
            ) {
                continue;
            }

            $this->fileStorage->deleteDirectory($run);
        }

        return $pruned;
    }

    /** The marker is raised first, or a transport that handles the message inline would settle it before it exists. */
    private function process(
        string $path,
        string $scope,
    ): void {
        $pending = $this->cache->getItem(
            $this->pendingKey(
                $path,
            ),
        );
        $pending->set(true);
        $pending->expiresAfter(self::PENDING_TTL);
        $this->cache->save($pending);

        $this->messageBus->dispatch(
            new ProcessContentImageMessage(
                $path,
                $scope,
                $this->namespace(),
            ),
        );
    }

    /** Hashed because a stored path contains characters PSR-6 reserves. */
    private function pendingKey(
        string $path,
    ): string {
        return 'content_image_pending.' . $this->namespace()->value . '.' . hash(
            'sha256',
            $path,
        );
    }

    protected function directory(
        string $scope,
    ): string {
        return $this->namespace()->directory($scope);
    }

    protected function rewrite(
        ?string $content,
        string $from,
        string $to,
    ): ?string {
        if (null === $content) {
            return null;
        }

        return str_replace(
            $from . '/',
            $to . '/',
            $content,
        );
    }

    /** What a pending area leaves behind once its files have moved; a subclass with a deeper layout removes more. */
    protected function deletePendingArea(
        string $from,
    ): void {
        $this->fileStorage->deleteDirectory($from);
    }

    protected function parentDirectory(
        string $path,
    ): string {
        $segments = explode(
            '/',
            $path,
        );
        array_pop($segments);

        return implode(
            '/',
            $segments,
        );
    }
}
