<?php

declare(strict_types=1);

namespace App\Message\Application;

use App\Entity\Application\Enums\StorageNamespace;

/**
 * Like {@see \App\Message\Photo\ProcessImageVariantsMessage}, but the browser waits on the outcome, so the message
 * includes the scope, which names the topic to publish on, and the namespace, which names the store that settles it.
 */
class ProcessContentImageMessage
{
    public function __construct(
        private readonly string $sourcePath,
        private readonly string $scope,
        private readonly StorageNamespace $namespace,
    ) {
    }

    public function getSourcePath(): string
    {
        return $this->sourcePath;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getNamespace(): StorageNamespace
    {
        return $this->namespace;
    }
}
