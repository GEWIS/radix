<?php

declare(strict_types=1);

namespace App\Security\User;

use Psr\Clock\ClockInterface;
use Redis;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function count;
use function ctype_digit;
use function explode;
use function hash_equals;
use function is_string;
use function max;

/**
 * Time-bounded "sudo mode" grant, stored in Valkey under the firewall and PHP session it was given on.
 *
 * One sliding expiration, extended by every guarded write so a long edit is not interrupted by a prompt part of the
 * way through it. A GET does not extend it, so an idle page still expires.
 *
 * Granted by the sudo-confirmation flow after the user re-proves identity; either by providing their password or their
 * password + MFA if that is enabled for their account. Checked by {@see SudoVoter} on the 'SUDO' attribute.
 *
 * A grant is scoped to the firewall it was given on and the account it was given to. One browser has one PHP session
 * and both firewalls read it, so a single key would let a representative confirming their company password unlock
 * the administration for whichever member the same browser was signed in as.
 *
 * The grant has a key of its own instead of being stored on the session because sessions are read and written whole
 * and Valkey does not lock them. A request from a second tab that read the session before the grant was written puts
 * its copy back afterwards, which would drop the grant and return the user to the prompt they had just completed. A
 * SETEX on a single key cannot be overwritten that way.
 *
 * The key includes the PHP session ID, so a grant is unreachable once that session ends and session.use_strict_mode
 * stops the ID being issued again.
 */
final class SudoMode
{
    private const string KEY_PREFIX = 'gws_sudo_';

    /** A user identifier can contain a colon, so it goes last and the value is split into two parts only. */
    private const string VALUE_DELIMITER = ':';

    /** The fields of the stored value, in order: the last extension and the identifier. */
    private const int VALUE_PARTS = 2;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly SudoSession $session,
        #[Autowire(service: 'Redis')]
        private readonly Redis $redis,
        #[Autowire(param: 'app.sudo_ttl')]
        private readonly int $ttlSeconds,
    ) {
    }

    public function isActive(): bool
    {
        return $this->remainingSeconds() > 0;
    }

    public function grant(): void
    {
        $this->write($this->clock->now()->getTimestamp());
    }

    /**
     * Extends the expiration.
     *
     * Called only for a guarded write. A GET does not extend it, because a component that re-renders on a timer would
     * otherwise keep a grant valid without user interaction.
     *
     * An expired grant is not revived, and nothing is written where there is no grant: this runs on every
     * authenticated write, and would otherwise create a key for a user who never confirmed.
     */
    public function touch(): void
    {
        $lastActiveAt = $this->read();
        if (null === $lastActiveAt) {
            return;
        }

        $now = $this->clock->now()->getTimestamp();
        if ($now >= $lastActiveAt + $this->ttlSeconds) {
            return;
        }

        $this->write($now);
    }

    public function revoke(): void
    {
        $key = $this->key();

        if (null === $key) {
            return;
        }

        $this->redis->del($key);
    }

    /**
     * Drops the grant of a session other than the one making this request, which is what signing another device out
     * has to do. Without it the grant would outlive the session it was given on by up to its own expiry.
     */
    public function revokeSession(
        Firewall $firewall,
        string $phpSessionId,
    ): void {
        if ('' === $phpSessionId) {
            return;
        }

        $this->redis->del(
            self::KEY_PREFIX . $this->session->of(
                $firewall,
                $phpSessionId,
            ),
        );
    }

    /**
     * The seconds until the expiration.
     */
    public function remainingSeconds(): int
    {
        $lastActiveAt = $this->read();
        if (null === $lastActiveAt) {
            return 0;
        }

        return max(
            0,
            $lastActiveAt + $this->ttlSeconds - $this->clock->now()->getTimestamp(),
        );
    }

    /**
     * The last extension of this session's grant, or null when there is no valid grant.
     */
    private function read(): ?int
    {
        $identifier = $this->session->userIdentifier();
        if (null === $identifier) {
            return null;
        }

        $key = $this->key();
        if (null === $key) {
            return null;
        }

        $grant = $this->redis->get($key);
        if (!is_string($grant)) {
            return null;
        }

        $parts = explode(
            self::VALUE_DELIMITER,
            $grant,
            self::VALUE_PARTS,
        );
        if (self::VALUE_PARTS !== count($parts)) {
            return null;
        }

        [
            $lastActiveAt,
            $grantedTo,
        ] = $parts;
        if (
            !ctype_digit($lastActiveAt)
            || !hash_equals(
                $grantedTo,
                $identifier,
            )
        ) {
            return null;
        }

        return (int) $lastActiveAt;
    }

    private function write(int $lastActiveAt): void
    {
        $identifier = $this->session->userIdentifier();
        if (null === $identifier) {
            return;
        }

        $key = $this->key();
        if (null === $key) {
            return;
        }

        $this->redis->setex(
            $key,
            $this->ttlSeconds,
            $lastActiveAt . self::VALUE_DELIMITER . $identifier,
        );
    }

    private function key(): ?string
    {
        $suffix = $this->session->current();

        return null === $suffix
            ? null
            : self::KEY_PREFIX . $suffix;
    }
}
