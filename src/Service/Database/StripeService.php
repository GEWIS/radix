<?php

declare(strict_types=1);

namespace App\Service\Database;

use App\Entity\Database\CheckoutSession as CheckoutSessionModel;
use App\Entity\Database\Enums\CheckoutSessionStates;
use App\Entity\Database\ProspectiveMember as ProspectiveMemberModel;
use App\Message\Database\RegistrationUpdate;
use App\Repository\Database\ActionLinkRepository;
use App\Repository\Database\CheckoutSessionRepository;
use App\Service\Database\Member as MemberService;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Stripe\ApiResource;
use Stripe\Charge;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;

use function get_debug_type;
use function intval;
use function sprintf;
use function strval;
use function time;

class StripeService
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ActionLinkRepository $actionLinkRepository,
        private readonly CheckoutSessionRepository $checkoutSessionRepository,
        private readonly MemberService $memberService,
        private readonly string $stripeApiVersion,
        private readonly string $stripeSecretKey,
        private readonly string $stripeWebhookSigningKey,
        private readonly string $stripeMembershipPriceId,
        private readonly string $stripeCancelUrl,
        private readonly string $stripeSuccessUrl,
    ) {
    }

    /**
     * A `CheckoutSession` record is kept for the prospective member, so the register can later check whether the
     * Checkout Session and the payment it led to succeeded.
     *
     * Returns the URL of the Stripe checkout page on which the user can pay.
     */
    public function getCheckoutLink(ProspectiveMemberModel $prospectiveMember): ?string
    {
        $session = $this->createCheckoutSession($prospectiveMember);

        if (null === $session) {
            return null;
        }

        $checkoutSession = new CheckoutSessionModel();
        $checkoutSession->prospectiveMember = $prospectiveMember;
        $checkoutSession->checkoutId = $session->id;
        $checkoutSession->created = self::fromTimestamp($session->created);
        $checkoutSession->expiration = self::fromTimestamp($session->expires_at);
        $this->checkoutSessionRepository->persist($checkoutSession);

        return $session->url;
    }

    /**
     * Get the id of a prospective member from the Checkout Session.
     */
    public function getLidnrFromCheckoutSession(string $sessionId): ?int
    {
        if (
            '' === $sessionId
            || 'null' === $sessionId
        ) {
            return null;
        }

        $checkoutSession = $this->getCheckoutSession($sessionId);

        if (null === $checkoutSession) {
            return null;
        }

        return intval($checkoutSession->client_reference_id);
    }

    /**
     * Try to restart the active Checkout Session; if that is not possible, create a new Checkout Session.
     */
    public function restartCheckoutLink(ProspectiveMemberModel $prospectiveMember): ?string
    {
        $lastCheckoutStub = $this->checkoutSessionRepository->findLatest($prospectiveMember);

        if (null === $lastCheckoutStub) {
            // A prospective member must have at least one Checkout Session, but none is on file; ignore this for
            // now and create a new Checkout Session.
            return $this->getCheckoutLink($prospectiveMember);
        }

        if (
            CheckoutSessionStates::Paid === $lastCheckoutStub->state
            || CheckoutSessionStates::Pending === $lastCheckoutStub->state
        ) {
            // The Checkout Session is finalised or will be after payment processing, so it cannot be restarted.
            return null;
        }

        // If the Checkout Session was recovered, go back to the original one, which has the correct expiration
        // and Recovery URL.
        $lastCheckoutStub = $lastCheckoutStub->getRecoveredFrom() ?? $lastCheckoutStub;

        if (CheckoutSessionStates::Failed === $lastCheckoutStub->state) {
            // The last payment failed: create a new Checkout Session so the user can try again.
            return $this->getCheckoutLink($prospectiveMember);
        }

        if (CheckoutSessionStates::Expired === $lastCheckoutStub->state) {
            // The Checkout Session has already been abandoned.

            if (new DateTimeImmutable() >= $lastCheckoutStub->expiration) {
                // The Checkout Session is completely abandoned, as the maximum expiration for the recovery URL of 30
                // days has passed. Do NOT allow recovery of this session before scheduled deletion.

                if (null !== ($paymentLink = $prospectiveMember->getPaymentLink())) {
                    // Disable the payment link in case the prospective member tries again.
                    $paymentLink->used = true;
                    $this->actionLinkRepository->persist($paymentLink);
                }

                return null;
            }

            // The Checkout Session is not completely abandoned yet, so return the recovery URL.
            return $lastCheckoutStub->getRecoveryUrl();
        }

        // The Checkout Session is still valid, at least at this point (not necessarily when the prospective member
        // finally submits).
        return $this->getCheckoutSession($lastCheckoutStub->checkoutId)?->url;
    }

    /**
     * Create a Checkout Session through the Stripe API. The required parameters are documented at
     * {@link https://stripe.com/docs/api/checkout/sessions/object}.
     */
    private function createCheckoutSession(ProspectiveMemberModel $prospectiveMember): ?CheckoutSession
    {
        try {
            return $this->getClient()->checkout->sessions->create([
                'line_items' => [
                    [
                        'price' => $this->stripeMembershipPriceId,
                        'quantity' => 1,
                    ],
                ],
                'mode' => 'payment',
                'payment_intent_data' => [
                    'statement_descriptor' => 'GEWIS Membership ' . $prospectiveMember->lidnr,
                ],
                'cancel_url' => $this->stripeCancelUrl,
                'success_url' => $this->stripeSuccessUrl,
                'expires_at' => time() + 3600,
                'after_expiration' => [
                    'recovery' => [
                        'enabled' => true,
                    ],
                ],
                'client_reference_id' => strval($prospectiveMember->lidnr),
                'customer_email' => $prospectiveMember->email,
            ]);
        } catch (ApiErrorException $e) {
            // Never throw: that would break the enrolment flow. The error is logged instead.
            $this->logger->error($e->getMessage() . ' ' . $e->getTraceAsString());
        }

        return null;
    }

    private function getCheckoutSession(string $sessionId): ?CheckoutSession
    {
        try {
            return $this->getClient()->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException $e) {
            // Never throw: that would break the enrolment flow. The error is logged instead.
            $this->logger->error($e->getMessage() . ' ' . $e->getTraceAsString());
        }

        return null;
    }

    /**
     * Create a refund for a prospective member. Returns `true` iff the Refund was successfully created.
     */
    public function createRefund(ProspectiveMemberModel $prospectiveMember): ?true
    {
        if (null !== ($checkoutSession = $this->checkoutSessionRepository->findLatest($prospectiveMember))) {
            try {
                // The PaymentIntent is retrieved to obtain its latest Charge.
                $paymentIntent = $this->getClient()->paymentIntents->retrieve($checkoutSession->paymentIntentId);

                $charge = $paymentIntent->latest_charge;
                if ($charge instanceof Charge) {
                    $charge = $charge->id;
                }

                if (null === $charge) {
                    $this->logger->error(
                        sprintf(
                            'No charge found for payment intent %s. Not refunding.',
                            $checkoutSession->paymentIntentId,
                        ),
                    );

                    return null;
                }

                $this->getClient()->refunds->create(['charge' => $charge]);
            } catch (ApiErrorException $e) {
                // Never throw: that would break the refund flow. The error is logged instead.
                $this->logger->error($e->getMessage() . ' ' . $e->getTraceAsString());

                return null;
            }

            $this->memberService->sendRegistrationUpdateEmail(
                $prospectiveMember,
                RegistrationUpdate::RefundCreated,
            );

            return true;
        }

        return null;
    }

    /**
     * Determine whether there is already a Refund for a prospective member. This does say nothing about the state of
     * such a Refund, just that it exists.
     */
    public function hasRefund(ProspectiveMemberModel $prospectiveMember): ?bool
    {
        if (null !== ($checkoutSession = $this->checkoutSessionRepository->findLatest($prospectiveMember))) {
            $paymentIntentId = $checkoutSession->paymentIntentId;
            if (null === $paymentIntentId) {
                // We have no PaymentIntent, so we cannot have a Refund.
                return null;
            }

            try {
                return 0 !== $this->getClient()->refunds->all([
                    'payment_intent' => $paymentIntentId,
                    'limit' => 1,
                ])->count();
            } catch (ApiErrorException $e) {
                // Never throw: that would break the refund flow. The error is logged instead.
                $this->logger->error($e->getMessage() . ' ' . $e->getTraceAsString());
            }
        }

        return null;
    }

    /**
     * Handle a webhook call from Stripe. The signature is the only thing that authenticates the call, so a payload
     * without a valid one is discarded before its contents are read.
     *
     * Returns whether the payload was accepted.
     */
    public function handleWebhook(
        string $payload,
        ?string $signature,
    ): bool {
        if (null === $signature) {
            return false;
        }

        $event = $this->verifyEvent(
            $payload,
            $signature,
        );

        if (null === $event) {
            return false;
        }

        $this->handleEvent($event);

        return true;
    }

    public function verifyEvent(
        string $content,
        string $signature,
    ): ?Event {
        try {
            return Webhook::constructEvent(
                $content,
                $signature,
                $this->stripeWebhookSigningKey,
            );
        } catch (UnexpectedValueException) {
            // Malformed JSON payload.
            return null;
        } catch (SignatureVerificationException) {
            // The signature is not valid.
            return null;
        }
    }

    /**
     * Handle the webhook events Stripe sends, to keep track of how Checkout Sessions, their payments and Refunds
     * evolve over time.
     */
    public function handleEvent(Event $event): void
    {
        if (Event::CHARGE_REFUND_UPDATED === $event->type) {
            $refund = $this->getObjectFromEvent(
                $event,
                Refund::class,
            );
            $status = $refund->status;

            if (
                Refund::STATUS_FAILED === $status
                || Refund::STATUS_REQUIRES_ACTION === $status
                || Refund::STATUS_CANCELED === $status
            ) {
                // Email the secretary about the issue while processing the refund: the ApplicatieBeheerCommissie
                // and/or treasurer must determine the cause and what needs to happen to resolve it.
                $this->memberService->sendRefundProblemEmail(
                    $refund->id,
                    $status,
                );
            }

            return;
        }

        $session = $this->getObjectFromEvent(
            $event,
            CheckoutSession::class,
        );
        $storedCheckoutSession = $this->checkoutSessionRepository->findById($session->id);

        if (null === $storedCheckoutSession) {
            // The Checkout Session we store can only be null if the prospective member is already removed, or when
            // it was recovered from an abandoned Checkout Session.

            if (null === $session->recovered_from) {
                // The Checkout Session was not recovered, so the prospective member has been removed; there is
                // nothing to process.
                return;
            }

            $originalCheckoutSession = $this->checkoutSessionRepository->findById($session->recovered_from);

            if (null === $originalCheckoutSession) {
                // The original Checkout Session does not exist, so the prospective member has been removed.
                return;
            }

            // Check whether this original Checkout Session has already been recovered from.
            if (false !== ($lastCheckoutStub = $originalCheckoutSession->getRecoveredBy()->last())) {
                if (CheckoutSessionStates::Paid === $lastCheckoutStub->state) {
                    // Do not allow processing of new events if the last recovered Checkout Session is 'PAID'.
                    return;
                }
            }

            // Create a Checkout Session for this recovery. Its state is left at 'CREATED' so that anything going
            // wrong remains easy to trace.
            $storedCheckoutSession = new CheckoutSessionModel();
            $storedCheckoutSession->prospectiveMember = $originalCheckoutSession->prospectiveMember;
            $storedCheckoutSession->checkoutId = $session->id;
            $storedCheckoutSession->created = self::fromTimestamp($session->created);
            $storedCheckoutSession->expiration = self::fromTimestamp($session->expires_at);
            $storedCheckoutSession->setRecoveredFrom($originalCheckoutSession);

            $this->checkoutSessionRepository->persist($storedCheckoutSession);
        }

        // If this is `null` the state is inconsistent: there is a Checkout Session but no payment link, so the
        // events below proceed without one.
        $paymentLink = $this->actionLinkRepository->findPaymentByProspectiveMember(
            intval($session->client_reference_id),
        );

        switch ($event->type) {
            case Event::CHECKOUT_SESSION_EXPIRED:
                // The prospective member did not complete the checkout within 24 hours, so the stored Checkout
                // Session is marked as expired.
                $storedCheckoutSession->state = CheckoutSessionStates::Expired;

                $recovery = $session->after_expiration?->recovery;

                if (
                    null !== $recovery
                    && null !== $recovery->expires_at
                    && null !== $recovery->url
                ) {
                    // This is the expiration of the very first Checkout Session of the prospective member; the
                    // Recovery URL is valid for 30 days.
                    $storedCheckoutSession->expiration = self::fromTimestamp($recovery->expires_at);
                    $storedCheckoutSession->setRecoveryUrl($recovery->url);
                }

                // (re)set the used state of the payment link to enable it.
                if (null !== $paymentLink) {
                    $paymentLink->used = false;
                }

                // Save changes before sending e-mail. This ensures we do not lose information if the e-mail fails.
                $this->checkoutSessionRepository->persist($storedCheckoutSession);

                if (null !== $session->after_expiration) {
                    // This event only happens once, 24 hours after the original Checkout Session, so the e-mail is
                    // sent only when the first Checkout Session expires. Any restarts will not result in e-mails for
                    // the prospective member.
                    $this->memberService->sendRegistrationUpdateEmail(
                        $storedCheckoutSession->prospectiveMember,
                        RegistrationUpdate::CheckoutExpired,
                    );
                }

                break;
            case Event::CHECKOUT_SESSION_COMPLETED:
                // The prospective member has completed the checkout but the payment may be delayed. If the payment
                // is not delayed, the stored Checkout Session is marked 'PAID' directly; otherwise it is 'PENDING'.
                if ('paid' === $session->payment_status) {
                    $storedCheckoutSession->state = CheckoutSessionStates::Paid;
                    $storedCheckoutSession->paymentIntentId = self::paymentIntentId($session->payment_intent);
                } else {
                    $storedCheckoutSession->state = CheckoutSessionStates::Pending;
                }

                // Either way, the payment link should not be active.
                if (null !== $paymentLink) {
                    $paymentLink->used = true;
                }

                break;
            case Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED:
                // A delayed payment has succeeded, so the stored Checkout Session is marked 'PAID'.
                $storedCheckoutSession->state = CheckoutSessionStates::Paid;
                $storedCheckoutSession->paymentIntentId = self::paymentIntentId($session->payment_intent);

                if (null !== $paymentLink) {
                    $paymentLink->used = true;
                }

                break;
            case Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED:
                // A delayed payment has failed.
                $storedCheckoutSession->state = CheckoutSessionStates::Failed;

                if (null !== $paymentLink) {
                    $paymentLink->used = false;
                }

                // Save changes before sending e-mail. This ensures we do not lose information if the e-mail fails.
                $this->checkoutSessionRepository->persist($storedCheckoutSession);

                $this->memberService->sendRegistrationUpdateEmail(
                    $storedCheckoutSession->prospectiveMember,
                    RegistrationUpdate::CheckoutFailed,
                );

                break;
            default:
                // Unknown event type.
                break;
        }

        if (null !== $paymentLink) {
            $this->actionLinkRepository->persist($paymentLink);
        }

        $this->checkoutSessionRepository->persist($storedCheckoutSession);
    }

    /**
     * Stripe returns every timestamp as Unix time.
     */
    private static function fromTimestamp(int $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $timestamp)->setTimezone(new DateTimeZone('Europe/Amsterdam'));
    }

    /**
     * Get the Stripe client.
     */
    private function getClient(): StripeClient
    {
        return new StripeClient([
            'api_key' => $this->stripeSecretKey,
            'stripe_version' => $this->stripeApiVersion,
        ]);
    }

    /**
     * Get the data.object of an event, only implemented for return types needed.
     * Types from https://docs.stripe.com/api/events/types
     *
     * @template T of ApiResource
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function getObjectFromEvent(
        Event $event,
        string $type,
    ): ApiResource {
        switch ($event->type) {
            // charge.* -> Charge
            case Event::CHARGE_CAPTURED:
            case Event::CHARGE_EXPIRED:
            case Event::CHARGE_FAILED:
            case Event::CHARGE_PENDING:
            case Event::CHARGE_REFUNDED:
            case Event::CHARGE_SUCCEEDED:
            case Event::CHARGE_UPDATED:
                $returnType = Charge::class;
                break;

            // refund.* -> Refund
            case Event::REFUND_CREATED:
            case Event::REFUND_FAILED:
            case Event::REFUND_UPDATED:
            // charge.refund.* -> Refund
            case Event::CHARGE_REFUND_UPDATED:
                $returnType = Refund::class;
                break;

            // checkout.session.* -> CheckoutSession
            case Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED:
            case Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED:
            case Event::CHECKOUT_SESSION_COMPLETED:
            case Event::CHECKOUT_SESSION_EXPIRED:
                $returnType = CheckoutSession::class;
                break;

            default:
                throw new UnexpectedValueException(
                    sprintf(
                        'Unhandled event type, got %s',
                        $event->type,
                    ),
                );
        }

        if ($type !== $returnType) {
            throw new UnexpectedValueException(
                sprintf(
                    'Requested type %s does not match expected type %s for event type %s',
                    $type,
                    $returnType,
                    $event->type,
                ),
            );
        }

        /** @psalm-suppress UndefinedMagicPropertyFetch */
        $object = $event->data->object;

        if ($object instanceof $type) {
            return $object;
        }

        throw new UnexpectedValueException(
            sprintf(
                'Data object of event is not of expected type %s, got %s',
                $type,
                get_debug_type($object),
            ),
        );
    }

    /**
     * The identifier of a payment intent. Stripe types an expandable field as either the id it was returned as or the
     * object that id refers to, and what is stored here is the id.
     */
    private static function paymentIntentId(string|PaymentIntent|null $paymentIntent): ?string
    {
        return $paymentIntent instanceof PaymentIntent
            ? $paymentIntent->id
            : $paymentIntent;
    }
}
