<?php

declare(strict_types=1);

namespace App\Message\User;

class PasswordResetRequestEmail
{
    public function __construct(
        private readonly string $email,
        private readonly ?int $membershipNumber = null,
    ) {
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getMembershipNumber(): ?int
    {
        return $this->membershipNumber;
    }
}
