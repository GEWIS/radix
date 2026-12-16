<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Entity\Application\Enums\MaintenanceStatus;
use App\Entity\Application\MaintenanceWindow;
use App\Repository\Application\MaintenanceWindowRepository;
use App\Security\User\UserChecker;
use App\Service\Application\MaintenanceStatusProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserCheckerTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testSignInIsAllowedWhenNoMaintenanceIsActive(): void
    {
        $this->checker(
            null,
            ['ROLE_USER'],
        )->checkPostAuth(self::createStub(UserInterface::class));
    }

    #[DoesNotPerformAssertions]
    public function testAdminsMaySignInDuringMaintenance(): void
    {
        $this->checker(
            $this->window(MaintenanceStatus::Full),
            [
                'ROLE_ADMIN',
                'ROLE_USER',
            ],
        )->checkPostAuth(self::createStub(UserInterface::class));
    }

    public function testNonAdminsCannotSignInWhileTheSiteIsFullyDown(): void
    {
        $this->expectException(CustomUserMessageAccountStatusException::class);

        $this->checker(
            $this->window(MaintenanceStatus::Full),
            ['ROLE_USER'],
        )->checkPostAuth(self::createStub(UserInterface::class));
    }

    /**
     * A read-only window leaves everyone reading, and what a user may read is decided by who they are signed in as.
     */
    #[DoesNotPerformAssertions]
    public function testAnyoneMayStillSignInWhileTheSiteIsReadOnly(): void
    {
        $this->checker(
            $this->window(MaintenanceStatus::ReadOnly),
            ['ROLE_USER'],
        )->checkPostAuth(self::createStub(UserInterface::class));
    }

    private function window(MaintenanceStatus $status): MaintenanceWindow
    {
        $window = new MaintenanceWindow();
        $window->status = $status;

        return $window;
    }

    /**
     * @param string[] $reachableRoles
     */
    private function checker(
        ?MaintenanceWindow $active,
        array $reachableRoles,
    ): UserChecker {
        $repository = self::createStub(MaintenanceWindowRepository::class);
        $repository->method('findActiveAt')->willReturn($active);

        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        $roleHierarchy = self::createStub(RoleHierarchyInterface::class);
        $roleHierarchy->method('getReachableRoleNames')->willReturn($reachableRoles);

        return new UserChecker(
            self::createStub(TranslatorInterface::class),
            new MaintenanceStatusProvider(
                $repository,
                $requestStack,
            ),
            $roleHierarchy,
        );
    }
}
