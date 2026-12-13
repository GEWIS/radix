<?php

declare(strict_types=1);

namespace App\Message\User;

use App\Entity\Application\Enums\NotificationType;
use DateTimeImmutable;

/**
 * Something happened to an account that its owner should be notified about: a sign-in, a password change, or a
 * second factor turned on or off.
 *
 * Everything the warning needs is included in the message. Narrowing this to the id of a row written moments ago
 * would let the worker run the lookup before the request has committed, and the warning would be lost.
 */
final readonly class SecurityNotificationMessage
{
    /**
     * @param array{browser?: string, system?: string, address?: string, network?: string, location?: string} $origin
     */
    public function __construct(
        private string $firewallName,
        private string $userIdentifier,
        private NotificationType $type,
        private array $origin,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function getFirewallName(): string
    {
        return $this->firewallName;
    }

    public function getUserIdentifier(): string
    {
        return $this->userIdentifier;
    }

    public function getType(): NotificationType
    {
        return $this->type;
    }

    /**
     * @return array{browser?: string, system?: string, address?: string, network?: string, location?: string}
     */
    public function getOrigin(): array
    {
        return $this->origin;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
