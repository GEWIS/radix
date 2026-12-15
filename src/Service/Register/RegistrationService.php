<?php

declare(strict_types=1);

namespace App\Service\Register;

use App\Entity\Register\MailingList;
use App\Entity\Register\PaymentLink as PaymentLinkModel;
use App\Entity\Register\ProspectiveMember as ProspectiveMemberModel;
use App\Form\Register\Registration\RegistrationData;
use App\Message\Register\RegistrationUpdate;
use App\Repository\Register\MailingListRepository;
use App\Repository\Register\ProspectiveMemberRepository;
use App\Service\Register\Member as MemberService;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * The public sign-up flow: everything between the registration form and a prospective member who is redirected to
 * the checkout.
 */
class RegistrationService
{
    /**
     * The department's own network, from which enrolment can be vouched for in person.
     */
    private const string MCS_NETWORK = '131.155.68.0/22';

    public function __construct(
        private readonly MailingListRepository $mailingListRepository,
        private readonly ProspectiveMemberRepository $prospectiveMemberRepository,
        private readonly MemberService $memberService,
        private readonly StripeService $stripeService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * During July an enrolment at the TU/e cannot be verified, so registration is closed to everyone who is not
     * present in the department.
     */
    public function isOpen(?string $clientIp): bool
    {
        if (7 !== (int) $this->clock->now()->format('n')) {
            return true;
        }

        if (null === $clientIp) {
            return false;
        }

        // The reverse proxy is on the department's network, so using its address would keep the form open for
        // everybody for the month it is meant to be closed.
        if (
            IpUtils::checkIp(
                $clientIp,
                Request::getTrustedProxies(),
            )
        ) {
            return false;
        }

        return IpUtils::checkIp(
            $clientIp,
            self::MCS_NETWORK,
        );
    }

    /**
     * The mailing lists available on the registration form.
     *
     * @return MailingList[]
     */
    public function getMailingListsOnForm(): array
    {
        return $this->mailingListRepository->findAllOnForm();
    }

    /**
     * Register a prospective member from the collected sign-up data and return the URL of their checkout page.
     */
    public function register(RegistrationData $data): string|RegistrationFailure
    {
        $prospectiveMember = $this->memberService->subscribe($data);

        if (null === $prospectiveMember) {
            return RegistrationFailure::EmailTaken;
        }

        // Always sent, and sent before the checkout is created: it contains a payment link of its own, which is the
        // only way back into the flow if the checkout cannot be created.
        $this->memberService->sendRegistrationUpdateEmail(
            $prospectiveMember,
            RegistrationUpdate::Registration,
        );

        return $this->stripeService->getCheckoutLink($prospectiveMember)
            ?? RegistrationFailure::CheckoutUnavailable;
    }

    /**
     * Find the prospective member that Stripe sent back to us, if the Checkout Session is still known.
     */
    public function getProspectiveMemberByCheckoutSession(string $checkoutSessionId): ?ProspectiveMemberModel
    {
        $lidnr = $this->stripeService->getLidnrFromCheckoutSession($checkoutSessionId);

        if (null === $lidnr) {
            return null;
        }

        return $this->prospectiveMemberRepository->find($lidnr);
    }

    /**
     * Send a prospective member their payment link again, which generates a new token and invalidates the previous
     * one. False when the fee is already settled, so there is nothing to pay.
     */
    public function resendPaymentLink(ProspectiveMemberModel $prospectiveMember): bool
    {
        if (!$prospectiveMember->canResendPaymentLink()) {
            return false;
        }

        $this->memberService->sendRegistrationUpdateEmail(
            $prospectiveMember,
            RegistrationUpdate::PaymentLinkResent,
        );

        return true;
    }

    /**
     * Send a prospective member back to the checkout with their payment link, returning the URL to continue at.
     */
    public function restartCheckout(PaymentLinkModel $paymentLink): string|CheckoutRestartFailure
    {
        if ($paymentLink->used) {
            return CheckoutRestartFailure::LinkUnusable;
        }

        return $this->stripeService->restartCheckoutLink($paymentLink->prospectiveMember)
            ?? CheckoutRestartFailure::CheckoutUnavailable;
    }

    /**
     * Remove a prospective member, refunding the membership fee first if it was already paid.
     */
    public function removeProspectiveMember(ProspectiveMemberModel $prospectiveMember): ProspectiveMemberRemoval
    {
        if (!$prospectiveMember->canBeDeleted()) {
            return ProspectiveMemberRemoval::NotRemovable;
        }

        if ($prospectiveMember->isPaymentSettled()) {
            $hasRefund = $this->stripeService->hasRefund($prospectiveMember);

            if (null === $hasRefund) {
                return ProspectiveMemberRemoval::RefundStatusUnknown;
            }

            if (
                !$hasRefund
                && null === $this->stripeService->createRefund($prospectiveMember)
            ) {
                return ProspectiveMemberRemoval::RefundFailed;
            }
        }

        // Only now: a prospective member who is no longer on file can no longer be refunded.
        $this->memberService->removeProspective($prospectiveMember);

        return ProspectiveMemberRemoval::Removed;
    }
}
