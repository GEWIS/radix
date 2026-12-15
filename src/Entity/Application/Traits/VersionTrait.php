<?php

declare(strict_types=1);

namespace App\Entity\Application\Traits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Version;

trait VersionTrait
{
    /**
     * An integer version. Doctrine's docs prefer version numbers: they cannot potentially conflict in a highly
     * concurrent environment.
     */
    #[Version]
    #[Column(
        type: Types::INTEGER,
        options: ['default' => 1000],
    )]
    private int $version;
}
