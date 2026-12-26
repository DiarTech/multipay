<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\ReceiptInterface;

/**
 * The gateway verified the payment, but of another amount than the one of the invoice.
 *
 * It is not a refusal: the money was taken. The receipt tells what was paid, to give it back or to look into it.
 */
class AmountMismatchException extends InvalidPaymentException
{
    /**
     * AmountMismatchException constructor.
     */
    public function __construct(
        private readonly ReceiptInterface $receipt,
        string $message = 'The paid amount is not the amount of the invoice.',
        int $code = 0
    ) {
        parent::__construct($message, $code);
    }

    /**
     * Retrieve the receipt of the payment the gateway verified.
     */
    public function getReceipt(): ReceiptInterface
    {
        return $this->receipt;
    }
}
