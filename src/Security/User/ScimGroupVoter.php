<?php

declare(strict_types=1);

namespace App\Security\User;

use App\Entity\Association\Body;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\User\GroupPermissionRepository;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function in_array;

/**
 * Authorizes managing SCIM groups. A body's custom groups belong to its keyholders (the chair and
 * the secretary, the members the body's key is granted to); the association-wide groups, which
 * are linked to no body, belong to the keyholders of a body the administration allowed to have
 * them, under {@see \App\Entity\User\Enums\UserRoles::GroupAdmin}; and the administrators manage
 * every group. A derived group is taken from the register and read-only for everyone, and the
 * vote refuses it for everyone, administrators included.
 *
 * @extends Voter<string, Group|Body>
 */
final class ScimGroupVoter extends Voter
{
    public const string MANAGE = 'SCIM_GROUP_MANAGE';

    public function __construct(
        private readonly Security $security,
        private readonly GroupPermissionRepository $groupPermissionRepository,
    ) {
    }

    #[Override]
    protected function supports(
        string $attribute,
        mixed $subject,
    ): bool {
        return (
            self::MANAGE === $attribute
            && ($subject instanceof Group || $subject instanceof Body)
        ) || UserRoles::GroupAdmin->value === $attribute;
    }

    #[Override]
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        // A derived group is taken from the register at every push; the administration offers no
        // action for it either, so no one may manage it.
        if (
            $subject instanceof Group
            && $subject->derived
        ) {
            return false;
        }

        if ($this->security->isGranted(UserRoles::Admin->value)) {
            return true;
        }

        if (UserRoles::GroupAdmin->value === $attribute) {
            return $this->isGroupAdmin($token->getUser());
        }

        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        // A group linked to no body belongs to the keyholders of a body the administration
        // allowed to manage association-wide groups.
        if (
            $subject instanceof Group
            && null === $subject->body
        ) {
            return $this->isGroupAdmin($user);
        }

        $body = $subject instanceof Group
            ? $subject->body
            : $subject;

        // A member can be installed in several functions of one body (an ordinary membership
        // beside the chair's), so every installation of the body is scanned, not only the first.
        $bodyId = $body->id;
        $mayManage = false;
        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            if ($installation->body->id !== $bodyId) {
                continue;
            }

            $mayManage = $mayManage
                || InstallationFunctions::Chair === $installation->function
                || InstallationFunctions::Secretary === $installation->function;
        }

        return $mayManage;
    }

    /**
     * Whether the user is the chair or the secretary of a body the administration allowed to
     * manage association-wide groups.
     */
    private function isGroupAdmin(mixed $user): bool
    {
        if (!$user instanceof User) {
            return false;
        }

        $allowedBodyIds = $this->groupPermissionRepository->findAllowedBodyIds();
        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            if (
                !in_array(
                    $installation->body->id,
                    $allowedBodyIds,
                    true,
                )
            ) {
                continue;
            }

            if (
                InstallationFunctions::Chair === $installation->function
                || InstallationFunctions::Secretary === $installation->function
            ) {
                return true;
            }
        }

        return false;
    }
}
