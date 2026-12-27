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
     * @param bool           $withFee whether the gateway may have added its fee to the amount, so the payer paid more
     * @param int|float|null $sent    the amount in rials the driver asked for, if not just the one of the invoice
     *
     * @throws AmountMismatchException
     */
    protected function requireInvoiceAmount(
        Receipt $receipt,
        bool $withFee = false,
        int|float|null $sent = null
    ): void {
        $paid = $receipt->getFacts()->amount;
        $expected = $sent ?? $this->convertAmountToRial($this->invoice->getAmount());

        if ($paid === null || $expected <= 0) {
            return;
        }

        if (!$this->isSameAmount($paid, $expected) && (!$withFee || $paid < $expected)) {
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

        if (!$this->isSameAmount($paid, $this->convertAmountToRial($this->invoice->getAmount()))) {
            throw new AmountMismatchException($receipt, $message, $code);
        }
    }

    /**
     * There is no part of a rial, so whichever way it was rounded, the amount is the same.
     */
    private function isSameAmount(int $paid, int|float $expected): bool
    {
        return abs($paid - $expected) < 1;
    }

    /**
     *  Convert given amount to rial
     */
    protected function convertAmountToRial(int|float $price): int|float
    {
        return $this->withoutNoise($price * $this->settings->currency->ratio());
    }

    /**
     * A price like 700000 * 1.1 is a hair above its whole number, which no gateway has to see.
     */
    private function withoutNoise(int|float $amount): int|float
    {
        return is_float($amount) ? round($amount, 4) : $amount;
    }

    /**
     *  Convert given amount to toman
     */
    protected function convertAmountToToman(int|float $price): int|float
    {
        return $this->withoutNoise($this->convertAmountToRial($price) / 10);
    }

    /**
     * Convert the given amount to whole tomans, for the gateways that take no part of one: a part is rounded up.
     */
    protected function convertAmountToWholeTomans(int|float $price): int
    {
        return (int) ceil($this->convertAmountToToman($price));
    }
}
