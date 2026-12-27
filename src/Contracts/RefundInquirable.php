<?php

namespace Shetabit\Multipay\Contracts;

use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\RefundInquiry;

/**
 * A driver that can look up the state of one refund at its gateway.
 */
interface RefundInquirable
{
    /**
     * Ask the gateway for the state of a refund, without changing it.
     *
     * A state that is not finished, and may still change without a new refund, is never told as a failed one: when nobody
     * can say what becomes of the refund, this throws an unclear exception.
     *
     * @param string|int|null $refundId the reference id of the receipt of the refund; null for the one in the details of
     *                                  the invoice, where the driver takes it from there
     *
     * @throws InvalidRefundException
     */
    public function inquireRefund(string|int|null $refundId = null): RefundInquiry;
}
