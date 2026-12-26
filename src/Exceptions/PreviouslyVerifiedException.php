<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\ReceiptInterface;

/**
 * The gateway verified the payment before: the answer of that verification may have been lost, or its callback came
 * again.
 */
class PreviouslyVerifiedException extends InvalidPaymentException
{
    private ReceiptInterface|null $receipt = null;

    /**
     * Keep the receipt of the payment, for the gateways that tell about it again.
     */
    public function withReceipt(ReceiptInterface $receipt): static
    {
        $this->receipt = $receipt;

        return $this;
    }

    /**
     * Retrieve the receipt of the payment, or null when the gateway told nothing about it.
     *
     * Before you use it, look whether its payment has been used already, and compare its amount with the one of the
     * order when the gateway told it.
     */
    public function getReceipt(): ReceiptInterface|null
    {
        return $this->receipt;
    }
}
