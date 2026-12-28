<?php

declare(strict_types=1);

namespace App\State\Api;

use App\Exception\Api\VersionIncompatible;
use App\Exception\Api\VersionRemoved;
use PHLAK\SemVer\Enums\Compare as SemanticCompare;
use PHLAK\SemVer\Version as SemanticVersion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function count;
use function str_starts_with;
use function substr;
use function usort;

final readonly class ApiVersionRegistry
{
    /** @var list<ApiContractVersion> */
    private array $versions;

    /**
     * @param list<string> $supportedVersions
     */
    public function __construct(
        #[Autowire(param: 'app.api.contract_versions')]
        array $supportedVersions,
    ) {
        $versions = [];

        foreach ($supportedVersions as $supportedVersion) {
            $versions[] = ApiContractVersion::fromWire($supportedVersion);
        }

        usort(
            $versions,
            static fn (ApiContractVersion $left, ApiContractVersion $right): int => SemanticVersion::compare(
                $left->semver,
                $right->semver,
            ),
        );

        $this->versions = $versions;
    }

    /**
     * @return list<ApiContractVersion>
     */
    public function all(): array
    {
        return $this->versions;
    }

    public function current(): ApiContractVersion
    {
        return $this->versions[count($this->versions) - 1];
    }

    public function findByWire(string $wire): ?ApiContractVersion
    {
        if (
            str_starts_with(
                $wire,
                'v',
            )
        ) {
            $wire = substr(
                $wire,
                1,
            );
        }

        foreach ($this->versions as $version) {
            if ($version->wire === $wire) {
                return $version;
            }
        }

        return null;
    }

    public function find(SemanticVersion $given): ?ApiContractVersion
    {
        return $this->findByWire((string) $given);
    }

    public function assertOperationAvailable(
        ?string $since,
        ?string $until,
        SemanticVersion $given,
    ): ApiContractVersion {
        if (
            null !== $since
            && $given->lt(
                new SemanticVersion($since),
                SemanticCompare::PATCH,
            )
        ) {
            throw new VersionIncompatible(
                new SemanticVersion($since),
                null,
                $given,
            );
        }

        if (
            null !== $until
            && !$given->lt(
                new SemanticVersion($until),
                SemanticCompare::PATCH,
            )
        ) {
            throw new VersionRemoved(
                new SemanticVersion($until),
                $given,
            );
        }

        $version = $this->find($given);

        if (null === $version) {
            $first = $this->versions[0];
            $last = $this->versions[count($this->versions) - 1];

            throw new VersionIncompatible(
                $first->semver,
                $last->semver,
                $given,
            );
        }

        return $version;
    }
}
