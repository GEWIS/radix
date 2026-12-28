<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\ConfigNamespaces;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Exception\Api\VersionExpected as VersionExpectedException;
use App\Exception\Api\VersionFormat as VersionFormatException;
use App\Exception\Api\VersionIncompatible as VersionIncompatibleException;
use App\Service\Application\Config as ConfigService;
use DateTimeImmutable;
use PHLAK\SemVer\Enums\Compare as SemanticCompare;
use PHLAK\SemVer\Exceptions\InvalidVersionException;
use PHLAK\SemVer\Version as SemanticVersion;
use Symfony\Contracts\Translation\TranslatorInterface;

use function max;
use function preg_replace;

class ApiService
{
    /**
     * The release that introduced the function lists; consumers on an older contract are rejected.
     */
    private const string FUNCTIONS_MINIMUM_VERSION = 'v4.3.3';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<non-empty-string, array{
     *  isAdministrative: bool,
     *  isLegacy: bool,
     *  translations: non-empty-array<array-key, string>
     * }>
     */
    public function getBodyFunctions(?string $acceptHeader): array
    {
        $this->assertVersion(
            new SemanticVersion(self::FUNCTIONS_MINIMUM_VERSION),
            null,
            $acceptHeader,
        );

        return InstallationFunctions::getMultilangArray($this->translator);
    }

    /**
     * @return array<non-empty-string, array{
     *  isLegacy: bool,
     *  translations: non-empty-array<array-key, string>
     * }>
     */
    public function getBoardFunctions(?string $acceptHeader): array
    {
        $this->assertVersion(
            new SemanticVersion(self::FUNCTIONS_MINIMUM_VERSION),
            null,
            $acceptHeader,
        );

        return BoardFunctions::getMultilangArray($this->translator);
    }

    /**
     * @return array{
     *     syncPaused: bool,
     *     syncPausedUntil: ?DateTimeImmutable,
     * }
     */
    public function getStatusFigures(): array
    {
        return [
            'syncPaused' => $this->isSyncPaused(),
            'syncPausedUntil' => $this->getSyncPausedUntil(),
        ];
    }

    /**
     * Flag to other applications using the register's API that they should wait with syncing
     */
    public function pauseSync(int $minutes): void
    {
        $syncPausedUntil = max(
            $this->getSyncPausedUntil(),
            new DateTimeImmutable()->modify('+' . $minutes . ' minutes'),
        );

        $this->configService->setConfig(
            ConfigNamespaces::DatabaseApi,
            'sync_paused',
            $syncPausedUntil,
        );
    }

    public function resumeSyncNow(): void
    {
        $this->configService->unsetConfig(
            ConfigNamespaces::DatabaseApi,
            'sync_paused',
        );
    }

    public function isSyncPaused(): bool
    {
        return $this->getSyncPausedUntil() > new DateTimeImmutable();
    }

    private function getSyncPausedUntil(): ?DateTimeImmutable
    {
        $pausedUntil = $this->configService->getConfig(
            ConfigNamespaces::DatabaseApi,
            'sync_paused',
        );

        if ($pausedUntil instanceof DateTimeImmutable) {
            return $pausedUntil;
        }

        return null;
    }

    /**
     * Function that asserts that the given api version is between two bounds.
     *
     * The version is negotiated through the `Accept` header, which is passed in verbatim.
     *
     * @throws VersionExpectedException if no version was given.
     * @throws VersionFormatException if the version cannot be parsed.
     */
    public function parseVersion(?string $acceptHeader): SemanticVersion
    {
        if (null === $acceptHeader) {
            throw new VersionExpectedException();
        }

        $count = 0;
        $value = preg_replace(
            pattern: '/application\\/vnd\\.gewis\\.gewisdb\\+json;version=(.*)/i',
            replacement: 'v${1}',
            subject: $acceptHeader,
            count: $count,
        );

        try {
            $given = new SemanticVersion($value);
        } catch (InvalidVersionException) {
            throw new VersionFormatException($value);
        }

        if (1 !== $count) {
            throw new VersionExpectedException();
        }

        return $given;
    }

    public function tryParseVersion(?string $acceptHeader): ?SemanticVersion
    {
        try {
            return $this->parseVersion($acceptHeader);
        } catch (VersionExpectedException | VersionFormatException) {
            return null;
        }
    }

    public function assertVersion(
        SemanticVersion $lower,
        ?SemanticVersion $upper,
        ?string $acceptHeader,
    ): void {
        $given = $this->parseVersion($acceptHeader);

        if (
            $given->lt(
                $lower,
                SemanticCompare::PATCH,
            )
        ) {
            throw new VersionIncompatibleException(
                $lower,
                $upper,
                $given,
            );
        }

        if (
            null !== $upper
            && $given->gt(
                $upper,
                SemanticCompare::PATCH,
            )
        ) {
            throw new VersionIncompatibleException(
                $lower,
                $upper,
                $given,
            );
        }
    }
}
