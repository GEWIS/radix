<?php

declare(strict_types=1);

namespace App\Tests\Security\Register;

use App\Entity\User\Enums\UserRoles;
use App\Security\Register\RegisterNetworkChecker;
use App\Security\Register\RegisterNetworkRoleHierarchy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * The register's roles are taken away here, which is what `access_control`, `#[IsGranted]` and every `is_granted()`
 * ultimately resolve through. What happens to the other roles matters as much: a secretary at home is still a member.
 */
final class RegisterNetworkRoleHierarchyTest extends TestCase
{
    private const array RANGES = ['131.155.68.0/24'];

    /** The hierarchy as `security.yaml` declares it, trimmed to what these assertions read. */
    private const array HIERARCHY = [
        'ROLE_MEMBER' => ['ROLE_USER'],
        'ROLE_ACTIVE_MEMBER' => ['ROLE_MEMBER'],
        'ROLE_REGISTER_ADMIN' => [
            'ROLE_REGISTER_READ_ONLY',
            'ROLE_REGISTER_MEMBER_READ_ONLY',
        ],
    ];

    public function testTheRegistersRolesSurviveOnTheNetwork(): void
    {
        $reachable = $this->hierarchyFor('131.155.68.69')->getReachableRoleNames([
            UserRoles::RegisterAdmin->value,
        ]);

        self::assertContains(
            UserRoles::RegisterAdmin->value,
            $reachable,
        );
        self::assertContains(
            UserRoles::RegisterReadOnly->value,
            $reachable,
        );
    }

    /** Both, not only the one assigned to the account: read-only is reached through the administrator's. */
    public function testBothOfThemAreGoneOffTheNetwork(): void
    {
        $reachable = $this->hierarchyFor('192.0.2.1')->getReachableRoleNames([
            UserRoles::RegisterAdmin->value,
        ]);

        self::assertNotContains(
            UserRoles::RegisterAdmin->value,
            $reachable,
        );
        self::assertNotContains(
            UserRoles::RegisterReadOnly->value,
            $reachable,
        );
    }

    /** The administrator reaches the member role, which is not one of the two that are withheld. */
    public function testTheMemberPagesSurviveOffTheNetwork(): void
    {
        $reachable = $this->hierarchyFor('192.0.2.1')->getReachableRoleNames([
            UserRoles::RegisterAdmin->value,
        ]);

        self::assertContains(
            UserRoles::RegisterMemberReadOnly->value,
            $reachable,
        );
    }

    /** A secretary reading this from home is still whatever else they are. */
    public function testEverythingElseIsUntouchedOffTheNetwork(): void
    {
        $reachable = $this->hierarchyFor('192.0.2.1')->getReachableRoleNames([
            UserRoles::ActiveMember->value,
            UserRoles::RegisterAdmin->value,
        ]);

        self::assertContains(
            UserRoles::ActiveMember->value,
            $reachable,
        );
        self::assertContains(
            UserRoles::Member->value,
            $reachable,
        );
        self::assertContains(
            UserRoles::User->value,
            $reachable,
        );
        self::assertNotContains(
            UserRoles::RegisterAdmin->value,
            $reachable,
        );
    }

    /** A list is filtered, not a name matched, so an inherited register role is withheld too. */
    public function testARoleInheritedFromElsewhereIsAlsoWithheld(): void
    {
        $hierarchy = new RegisterNetworkRoleHierarchy(
            new RoleHierarchy(['ROLE_SOMETHING_ELSE' => [UserRoles::RegisterReadOnly->value]]),
            $this->checkerFor('192.0.2.1'),
        );

        $reachable = $hierarchy->getReachableRoleNames(['ROLE_SOMETHING_ELSE']);

        self::assertContains(
            'ROLE_SOMETHING_ELSE',
            $reachable,
        );
        self::assertNotContains(
            UserRoles::RegisterReadOnly->value,
            $reachable,
        );
    }

    public function testAnUnconfiguredListLeavesEveryRoleAlone(): void
    {
        $hierarchy = new RegisterNetworkRoleHierarchy(
            new RoleHierarchy(self::HIERARCHY),
            new RegisterNetworkChecker(
                new RequestStack(),
                [],
            ),
        );

        self::assertContains(
            UserRoles::RegisterAdmin->value,
            $hierarchy->getReachableRoleNames([UserRoles::RegisterAdmin->value]),
        );
    }

    private function hierarchyFor(string $clientIp): RegisterNetworkRoleHierarchy
    {
        return new RegisterNetworkRoleHierarchy(
            new RoleHierarchy(self::HIERARCHY),
            $this->checkerFor($clientIp),
        );
    }

    private function checkerFor(string $clientIp): RegisterNetworkChecker
    {
        $stack = new RequestStack();
        $stack->push(Request::create(
            '/en/admin/members',
            server: ['REMOTE_ADDR' => $clientIp],
        ));

        return new RegisterNetworkChecker(
            $stack,
            self::RANGES,
        );
    }
}
