<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security\User;

use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Entity\User\GroupPermission;
use App\Repository\Association\BoardMemberRepository;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupPermissionRepository;
use App\Security\User\MfaRequirement;
use App\Security\User\ScimGroupVoter;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function in_array;
use function sprintf;
use function time;

/**
 * A body's chair and secretary and the administrators manage the body's custom SCIM groups. A
 * member can be installed in several functions of one body, so the vote scans every installation
 * of the body rather than stopping at the first; a member of one body has no vote over another.
 */
final class ScimGroupVoterTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    public function testAnAdminMayManageAnyBody(): void
    {
        $this->authenticate(8000);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $this->anBody(),
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $this->aCustomGroup(),
            ),
        );
    }

    public function testTheChairOfABodyMayManageItsGroups(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $chair->body,
            ),
        );

        $group = $this->aCustomGroup($chair->body);
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $group,
            ),
        );
    }

    /**
     * A derived group is taken from the register at every push; the administration offers no
     * action for it either, so the vote refuses it for everyone, administrators included.
     */
    public function testADerivedGroupIsRefusedForEveryone(): void
    {
        $derived = new Group(
            displayName: 'BOARD_Current',
        );
        $derived->sourceKey = 'current';
        $this->entityManager->persist($derived);
        $this->entityManager->flush();

        $this->authenticate(8000);
        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $derived,
            ),
            'An administrator may not manage a derived group.',
        );

        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);
        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $derived,
            ),
            'A chair may not manage a derived group either.',
        );
    }

    public function testTheSecretaryOfABodyMayManageItsGroups(): void
    {
        $secretary = $this->aCurrentInstallation(
            InstallationFunctions::Secretary,
        );
        $this->authenticate($secretary->member->lidnr);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $secretary->body,
            ),
        );
    }

    public function testABodyChairOfOneBodyHasNoVoteOverAnother(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        foreach (self::getContainer()->get(BodyRepository::class)->findAll() as $body) {
            if ($body->id === $chair->body->id) {
                continue;
            }

            $isChairOrSecretaryHere = false;
            foreach ($chair->member->getCurrentBodyInstallations() as $installation) {
                if (
                    $installation->body->id === $body->id
                    && in_array(
                        $installation->function,
                        [
                            InstallationFunctions::Chair,
                            InstallationFunctions::Secretary,
                        ],
                        true,
                    )
                ) {
                    $isChairOrSecretaryHere = true;

                    break;
                }
            }

            if ($isChairOrSecretaryHere) {
                continue;
            }

            self::assertFalse(
                $this->checker()->isGranted(
                    ScimGroupVoter::MANAGE,
                    $body,
                ),
                sprintf(
                    'Body %d is not the chair\'s body.',
                    $body->id,
                ),
            );

            return;
        }

        self::markTestSkipped('The seed must have more than one body.');
    }

    public function testAnOrdinaryMemberOfABodyMayNotManageItsGroups(): void
    {
        $ordinary = $this->anOrdinaryInstallation();
        $this->authenticate($ordinary->member->lidnr);

        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $ordinary->body,
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::VIEW,
                $ordinary->body,
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::VIEW,
            ),
        );
    }

    public function testAnInstalledMemberMayNotViewAnotherBody(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        $body = $this->aBodyNotInstalledIn($chair);
        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::VIEW,
                $body,
            ),
        );
    }

    public function testTheBoardMayViewEveryBody(): void
    {
        $now = new DateTimeImmutable();
        $boardMember = null;
        foreach (self::getContainer()->get(BoardMemberRepository::class)->findAll() as $candidate) {
            if (
                $candidate->installDate <= $now
                && (
                    null === $candidate->releaseDate
                    || $candidate->releaseDate > $now
                )
                && (
                    null === $candidate->dischargeDate
                    || $candidate->dischargeDate > $now
                )
            ) {
                $boardMember = $candidate;

                break;
            }
        }

        self::assertNotNull(
            $boardMember,
            'The seed must have a current board member.',
        );
        $this->authenticate($boardMember->member->lidnr);

        foreach (self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect() as $body) {
            self::assertTrue(
                $this->checker()->isGranted(
                    ScimGroupVoter::VIEW,
                    $body,
                ),
            );
        }
    }

    public function testTheAdministratorsMayViewEveryBody(): void
    {
        $this->authenticate(8000);

        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::VIEW,
                $this->anBody(),
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::VIEW,
            ),
        );
    }

    public function testTheChairOfAnAllowedBodyManagesAssociationWideGroups(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $permission = new GroupPermission($chair->body);
        $this->entityManager->persist($permission);
        $this->entityManager->flush();
        $this->authenticate($chair->member->lidnr);

        $group = $this->aCustomGroup();
        self::assertTrue(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $group,
            ),
        );
        self::assertTrue(
            $this->checker()->isGranted(
                UserRoles::GroupAdmin->value,
            ),
        );
    }

    public function testAnMfaInScopeUserWithoutEnrolmentIsDenied(): void
    {
        $this->authenticate(
            8000,
            mfa: false,
        );
        $body = $this->anBody();
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);

        $container = self::getContainer();
        $voter = new ScimGroupVoter(
            $container->get(Security::class),
            $container->get(GroupPermissionRepository::class),
            new MfaRequirement(true),
        );

        self::assertSame(
            Voter::ACCESS_DENIED,
            $voter->vote(
                $token,
                $body,
                [ScimGroupVoter::MANAGE],
            ),
        );

        self::assertInstanceOf(
            AbstractToken::class,
            $token,
        );
        $token->setAuthenticationProofs([
            AuthenticationMethod::MULTIPLE_FACTORS => time(),
        ]);
        self::assertSame(
            Voter::ACCESS_GRANTED,
            $voter->vote(
                $token,
                $body,
                [ScimGroupVoter::MANAGE],
            ),
        );
    }

    public function testTheChairOfAnUnallowedBodyHasNoVoteOverAssociationWideGroups(): void
    {
        $chair = $this->aCurrentInstallation(
            InstallationFunctions::Chair,
        );
        $this->authenticate($chair->member->lidnr);

        $group = $this->aCustomGroup();
        self::assertFalse(
            $this->checker()->isGranted(
                ScimGroupVoter::MANAGE,
                $group,
            ),
        );
        self::assertFalse(
            $this->checker()->isGranted(
                UserRoles::GroupAdmin->value,
            ),
        );
    }

    private function checker(): AuthorizationCheckerInterface
    {
        return self::getContainer()->get(AuthorizationCheckerInterface::class);
    }

    private function anBody(): Body
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        return $body;
    }

    private function aBodyNotInstalledIn(
        BodyMember $installation,
    ): Body {
        foreach (self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect() as $body) {
            if ($body->id === $installation->body->id) {
                continue;
            }

            $installed = false;
            foreach ($installation->member->getCurrentBodyInstallations() as $other) {
                if ($other->body->id === $body->id) {
                    $installed = true;

                    break;
                }
            }

            if (!$installed) {
                return $body;
            }
        }

        self::markTestSkipped('The seed must have a body the member is not installed in.');
    }

    /**
     * A current installation in a body where the member is neither chair nor secretary: the
     * member may view the body's derived groups but not manage its custom groups.
     */
    private function anOrdinaryInstallation(): BodyMember
    {
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $installation) {
            if (
                !$installation->isCurrent()
                || in_array(
                    $installation->function,
                    [
                        InstallationFunctions::Chair,
                        InstallationFunctions::Secretary,
                        InstallationFunctions::InactiveMember,
                    ],
                    true,
                )
            ) {
                continue;
            }

            $isChairOrSecretaryHere = false;
            foreach ($installation->member->getCurrentBodyInstallations() as $other) {
                if (
                    $other->body->id === $installation->body->id
                    && in_array(
                        $other->function,
                        [
                            InstallationFunctions::Chair,
                            InstallationFunctions::Secretary,
                        ],
                        true,
                    )
                ) {
                    $isChairOrSecretaryHere = true;

                    break;
                }
            }

            if (!$isChairOrSecretaryHere) {
                return $installation;
            }
        }

        self::markTestSkipped('The seed must have an ordinary body member.');
    }
}
