<?php

namespace Shetabit\Multipay\Exceptions;

/**
 * A refund that failed: the gateway refused it or could not be reached, or the invoice lacks what it needs.
 */
class InvalidRefundException extends InvalidPaymentException
{
    private string|int|null $refundId = null;

    /**
     * Keep the id the gateway gave the refund before it failed.
     */
    public function withRefundId(string|int|null $refundId): static
    {
        $this->refundId = $refundId;

        return $this;
    }

    /**
     * Retrieve the id of a refund that the gateway made, although it is not known to have been sent to the payer, or
     * null when there is none.
     *
     * Look the refund up by it, or go on with it, instead of asking for another one.
     */
    public function getRefundId(): string|int|null
    {
        return $this->refundId;
    }
}
