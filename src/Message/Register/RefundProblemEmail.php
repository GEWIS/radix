<?php

declare(strict_types=1);

namespace App\Message\Register;

/**
 * Tells the secretary that a membership fee refund did not go through.
 *
 * Contains what Stripe reported rather than a record of our own: the refund is the association's side of a payment
 * whose state only Stripe knows, and the secretary follows up by hand.
 */
class RefundProblemEmail
{
    public function __construct(
        private readonly string $refundId,
        private readonly string $refundStatus,
    ) {
    }

    public function getRefundId(): string
    {
        return $this->refundId;
    }

    public function getRefundStatus(): string
    {
        return $this->refundStatus;
    }
}
