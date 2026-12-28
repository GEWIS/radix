<?php

declare(strict_types=1);

namespace App\State\Api;

use InvalidArgumentException;
use PHLAK\SemVer\Enums\Compare as SemanticCompare;
use PHLAK\SemVer\Exceptions\InvalidVersionException;
use PHLAK\SemVer\Version as SemanticVersion;

use function sprintf;

final readonly class ApiContractVersion
{
    public function __construct(
        public SemanticVersion $semver,
        public string $wire,
    ) {
    }

    public static function fromWire(string $wire): self
    {
        try {
            $semver = new SemanticVersion($wire);
        } catch (InvalidVersionException $exception) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid API contract version "%s".',
                    $wire,
                ),
                0,
                $exception,
            );
        }

        return new self(
            $semver,
            (string) $semver,
        );
    }

    /**
     * Whether an operation or property with these bounds exists in this contract version.
     */
    public function permits(
        ?string $since,
        ?string $until,
    ): bool {
        if (
            null !== $since
            && $this->semver->lt(
                new SemanticVersion($since),
                SemanticCompare::PATCH,
            )
        ) {
            return false;
        }

        return null === $until
            || $this->semver->lt(
                new SemanticVersion($until),
                SemanticCompare::PATCH,
            );
    }
}
