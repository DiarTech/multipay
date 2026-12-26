<?php

namespace Shetabit\Multipay\Contracts;

use Shetabit\Multipay\Exceptions\InvalidRefundException;

/**
 * A driver whose gateway can take a payment back shortly after it was made, before its money moves.
 *
 * Unlike a refund, a reversal always gives the whole amount back, usually costs nothing, and is only possible for a
 * short while. A payment that is too old for it needs a refund.
 */
interface Reversible
{
    /**
     * Take the whole payment back.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface;

    /**
     * For how many minutes after the payment its gateway accepts a reversal, or null when its documentation does not
     * tell.
     *
     * Static, so that it can be asked without creating the driver.
     */
    public static function reversalMinutes(): int|null;
}
