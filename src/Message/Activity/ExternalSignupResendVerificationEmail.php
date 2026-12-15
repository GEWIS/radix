<?php

declare(strict_types=1);

namespace App\Message\Activity;

/**
 * Re-sends the double-opt-in confirmation email for an external sign-up whose original was lost. Mirrors
 * {@see \App\Message\User\PasswordResetRequestEmail}: the controller dispatches this unconditionally and the handler
 * performs the existence check off the request thread, so response timing never reveals whether an address
 * is signed up.
 */
class ExternalSignupResendVerificationEmail
{
    public function __construct(
        private readonly int $signupListId,
        private readonly string $email,
    ) {
    }

    public function getSignupListId(): int
    {
        return $this->signupListId;
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}
