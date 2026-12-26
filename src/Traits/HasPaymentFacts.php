<?php

namespace Shetabit\Multipay\Traits;

use Shetabit\Multipay\PaymentFacts;

/**
 * The facts of a payment, by the same names for every driver.
 */
trait HasPaymentFacts
{
    private PaymentFacts|null $paymentFacts = null;

    /**
     * Set what the gateway told about the payment.
     */
    public function withFacts(PaymentFacts $facts): static
    {
        $this->paymentFacts = $facts;

        return $this;
    }

    /**
     * Retrieve what the gateway told about the payment; a driver that tells nothing leaves every fact null.
     */
    public function getFacts(): PaymentFacts
    {
        return $this->paymentFacts ?? new PaymentFacts();
    }
}
