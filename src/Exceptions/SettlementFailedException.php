<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\UnclearAnswer;
use Throwable;

/**
 * The payment is verified, but its settlement failed: the payer has paid, and the money does not reach the merchant
 * yet.
 *
 * It is not a refusal. Ask for the settlement again with settle(), or take the payment back with reverse(). The receipt
 * holds the reference id and the details that both of them need.
 */
class SettlementFailedException extends InvalidPaymentException implements UnclearAnswer
{
    public function __construct(
        private readonly ReceiptInterface $receipt,
        string $message = '',
        int $code = 0,
        Throwable|null $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Retrieve the receipt of the verified payment.
     */
    public function getReceipt(): ReceiptInterface
    {
        return $this->receipt;
    }
}
