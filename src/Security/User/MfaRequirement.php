<?php

declare(strict_types=1);

namespace App\Security\User;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

use function array_diff;
use function array_intersect;
use function array_key_exists;
use function array_values;
use function in_array;
use function is_array;
use function method_exists;

/**
 * The roles for which the identity provider has to prove a second factor, and the ID token claim that proves it.
 *
 * Authentik enforces MFA for these roles; the check here keeps an authentication that arrived without the MFA proof
 * from keeping the roles that open the administration, board and register. Development sets `MFA_ENFORCEMENT` false
 * so seeded accounts can sign in without a device.
 */
final readonly class MfaRequirement
{
    private const array PROTECTED_ROLES = [
        UserRoles::Admin->value,
        UserRoles::Board->value,
        UserRoles::RegisterAdmin->value,
        UserRoles::RegisterReadOnly->value,
        UserRoles::RegisterMemberReadOnly->value,
    ];

    public function __construct(
        #[Autowire('%env(bool:MFA_ENFORCEMENT)%')]
        private bool $enforced = true,
    ) {
    }

    public function isRequiredFor(UserInterface $user): bool
    {
        if (
            !$this->enforced
            || !$user instanceof User
        ) {
            return false;
        }

        return [] !== array_intersect(
            $user->getRoles(),
            self::PROTECTED_ROLES,
        );
    }

    public function isSatisfiedBy(Passport $passport): bool
    {
        $amr = $passport->getAttribute('oidc_amr');

        return is_array($amr)
            && in_array(
                AuthenticationMethod::MULTIPLE_FACTORS,
                $amr,
                true,
            );
    }

    public function isSatisfiedByToken(TokenInterface $token): bool
    {
        if (
            !method_exists(
                $token,
                'getAuthenticationProofs',
            )
        ) {
            return false;
        }

        return array_key_exists(
            AuthenticationMethod::MULTIPLE_FACTORS,
            $token->getAuthenticationProofs(),
        );
    }

    /**
     * @param string[] $roles
     *
     * @return string[]
     */
    public function withoutProtectedRoles(array $roles): array
    {
        return array_values(array_diff(
            $roles,
            self::PROTECTED_ROLES,
        ));
    }
}
