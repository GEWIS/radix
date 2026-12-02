<?php

declare(strict_types=1);

namespace App\Security\User;

use Override;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants the `SUDO` attribute when the user has a live sudo-mode session grant.
 *
 * A denial asks the firewall for a re-authentication, so Symfony's `ExceptionListener` starts
 * {@see SudoReAuthenticationEntryPoint} rather than answering with a 403. The request is added to the vote the
 * `AccessDecision` carries, which is why a refusal has to carry that decision.
 *
 * Layered on top of {@see Symfony\Component\Security\Http\Authorization\AuthenticatedVoter}'s
 * `IS_AUTHENTICATED_REMEMBERED` check. We must never grant SUDO to a fully-anonymous token.
 *
 * Invoked by {@see \App\EventListener\User\SudoEnforcementListener} on every address in the areas it names. The
 * remaining {@code #[IsGranted(SudoVoter::ATTRIBUTE)]} attributes are on what those addresses do not cover, such as
 * the live components an administration page is built from.
 *
 * @extends Voter<string, mixed>
 */
final class SudoVoter extends Voter
{
    public const string ATTRIBUTE = 'SUDO';

    public function __construct(
        private readonly SudoMode $sudoMode,
    ) {
    }

    #[Override]
    protected function supports(
        string $attribute,
        mixed $subject,
    ): bool {
        return self::ATTRIBUTE === $attribute;
    }

    #[Override]
    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null,
    ): bool {
        if ($token instanceof NullToken) {
            return false;
        }

        if ($this->sudoMode->isActive()) {
            return true;
        }

        $vote?->requestReAuthentication(self::ATTRIBUTE);

        return false;
    }
}
