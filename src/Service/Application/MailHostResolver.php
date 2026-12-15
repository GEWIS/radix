<?php

declare(strict_types=1);

namespace App\Service\Application;

use Egulias\EmailValidator\EmailLexer;
use Egulias\EmailValidator\Result\Reason\UnableToGetDNSRecord;
use Egulias\EmailValidator\Validation\DNSCheckValidation;
use Egulias\EmailValidator\Validation\DNSGetRecordWrapper;
use Psr\Log\LoggerInterface;

/**
 * Whether a hostname can be delivered mail, as far as DNS can tell.
 *
 * The lookup itself is `egulias/email-validator`'s, which is already here for `symfony/mime` and covers three cases
 * a pair of `getmxrr()`/`gethostbynamel()` calls does not: a null MX (RFC 7505) is a domain that explicitly accepts
 * no mail, as opposed to one with no MX record; a host may be reachable over AAAA alone; and a resolver failure is a
 * different outcome from a domain that does not exist.
 *
 * That last distinction is what this class acts on, by refusing. A check that lets addresses through whenever it
 * cannot perform the check would let the registration e-mail, which contains the payment link, reach someone whose
 * address does not work, who can pay and then have no way back into the flow. An outage is logged instead; a resolver
 * failure is the deployment's problem to notice, not something to infer from a wave of rejected registrations.
 *
 * The library checks the parent domain labels, so `someone@typo.gewis.nl` is accepted on `gewis.nl`'s records. A
 * subdomain typo therefore gets through where a hand-rolled check caught it; being correct about null MX and resolver
 * failures matters more than that.
 *
 * Deliberately not final: it is the seam a test replaces to keep the network out of the suite.
 */
readonly class MailHostResolver
{
    public function __construct(
        private LoggerInterface $logger,
        private DNSGetRecordWrapper $dnsGetRecordWrapper = new DNSGetRecordWrapper(),
    ) {
    }

    public function canReceiveMail(string $hostname): bool
    {
        $validation = new DNSCheckValidation($this->dnsGetRecordWrapper);

        // The library takes an address and looks at what follows the last `@`; the caller already has the host, so
        // a local part is prefixed to it.
        if (
            $validation->isValid(
                'postmaster@' . $hostname,
                new EmailLexer(),
            )
        ) {
            return true;
        }

        if ($validation->getError()?->reason() instanceof UnableToGetDNSRecord) {
            $this->logger->warning(
                'The mail host of an address could not be looked up; the address was refused.',
                ['hostname' => $hostname],
            );
        }

        return false;
    }
}
