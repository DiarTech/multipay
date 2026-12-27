<?php

namespace Shetabit\Multipay\Traits;

use Shetabit\Multipay\Constants\RefundStatus;

/**
 * How far the refund of a receipt is.
 */
trait HasRefundStatus
{
    private RefundStatus|null $refundStatus = null;

    /**
     * Set how far the refund is.
     */
    public function withRefundStatus(RefundStatus $status): static
    {
        $this->refundStatus = $status;

        return $this;
    }

    /**
     * Retrieve how far the refund is, or null when the gateway does not tell, or when the receipt is of something else.
     */
    public function getRefundStatus(): RefundStatus|null
    {
        return $this->refundStatus;
    }
}
