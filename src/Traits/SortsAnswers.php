<?php

namespace Shetabit\Multipay\Traits;

use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PaymentRefusedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\PurchaseRefusedException;
use Shetabit\Multipay\Exceptions\RefundRefusedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Exceptions\UnclearPurchaseException;
use Shetabit\Multipay\Exceptions\UnclearRefundException;

/**
 * Tells the refusals of a gateway from the answers that settle nothing.
 */
trait SortsAnswers
{
    /**
     * The exception for a code the gateway answered a purchase, a verification or a refund with.
     *
     * A code in neither list, like an undocumented one or one about the settings of the merchant, gets the plain
     * exception: it does not tell what became of the payment.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception what the step throws
     * @param list<int|string>                                              $refused   the documented codes of a refusal
     * @param list<int|string>                                              $unclear   the documented codes of a gateway
     *                                                                                 that does not know either
     * @param int|null                                                      $status    the code for the exception, if
     *                                                                                 not the one of the gateway
     */
    protected function failure(
        string $exception,
        string $message,
        int|string|null $code,
        array $refused,
        array $unclear = [],
        int|null $status = null,
    ): PurchaseFailedException|InvalidPaymentException {
        $isIn = static fn (array $codes): bool => in_array((string) $code, array_map(strval(...), $codes), true);

        $class = match (true) {
            $isIn($unclear) => match ($exception) {
                PurchaseFailedException::class => UnclearPurchaseException::class,
                InvalidRefundException::class => UnclearRefundException::class,
                default => UnclearPaymentException::class,
            },
            $isIn($refused) => match ($exception) {
                PurchaseFailedException::class => PurchaseRefusedException::class,
                InvalidRefundException::class => RefundRefusedException::class,
                default => PaymentRefusedException::class,
            },
            default => $exception,
        };

        return new $class($message, $status ?? (is_numeric($code) ? (int) $code : 0));
    }
}
