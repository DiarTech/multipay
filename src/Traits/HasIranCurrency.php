<?php

namespace Shetabit\Multipay\Traits;

use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Receipt;

trait HasIranCurrency
{
    /**
     * Refuse a verified payment of another amount than the one of the invoice, by the facts of its receipt.
     *
     * Without an amount on either side there is nothing to compare: an invoice made only to verify may have none.
     *
     * @param bool $withFee whether the gateway may have added its fee to the amount, so the payer paid more
     *
     * @throws AmountMismatchException
     */
    protected function requireInvoiceAmount(Receipt $receipt, bool $withFee = false): void
    {
        $paid = $receipt->getFacts()->amount;
        $expected = (int) round((float) $this->convertAmountToRial($this->invoice->getAmount()));

        if ($paid === null || $expected <= 0) {
            return;
        }

        if ($withFee ? $paid < $expected : $paid !== $expected) {
            throw new AmountMismatchException($receipt);
        }
    }

    /**
     * Refuse a verified payment of any other amount than the one of the invoice, also when the invoice has none: for
     * the gateways that always tell the amount and leave comparing it to the merchant.
     *
     * @throws AmountMismatchException
     * @throws UnclearPaymentException when the gateway told no amount
     */
    protected function requireExactAmount(Receipt $receipt, string $message, int $code = 0): void
    {
        $paid = $receipt->getFacts()->amount;

        if ($paid === null) {
            throw new UnclearPaymentException($message, $code);
        }

        if ($paid !== (int) round((float) $this->convertAmountToRial($this->invoice->getAmount()))) {
            throw new AmountMismatchException($receipt, $message, $code);
        }
    }

    /**
     *  Convert given amount to rial
     */
    protected function convertAmountToRial(int|float $price): int|float
    {
        return $price * $this->settings->currency->ratio();
    }

    /**
     *  Convert given amount to toman
     */
    protected function convertAmountToToman(int|float $price): int|float
    {
        return $this->convertAmountToRial($price) / 10;
    }
}
