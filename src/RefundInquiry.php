<?php

namespace Shetabit\Multipay;

use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Traits\HasDetail;

/**
 * The state of a refund, as the gateway reported it to an inquiry.
 *
 * The status is the same for every driver; the details hold the answer of the gateway.
 */
final class RefundInquiry
{
    use HasDetail;

    /**
     * RefundInquiry constructor.
     *
     * @param string $driver   name of the payment driver
     * @param string $refundId the id the refund was looked up with
     */
    public function __construct(
        private readonly string $driver,
        private readonly string $refundId,
        private readonly RefundStatus $status,
    ) {
    }

    /**
     * Retrieve driver's name
     */
    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * Retrieve the id the refund was looked up with.
     */
    public function getRefundId(): string
    {
        return $this->refundId;
    }

    /**
     * Retrieve the state of the refund.
     */
    public function getStatus(): RefundStatus
    {
        return $this->status;
    }
}
