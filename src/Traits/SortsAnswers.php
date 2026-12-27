<?php

namespace Shetabit\Multipay\Traits;

use Shetabit\Multipay\Constants\RefundStatus;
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
            $isIn($unclear) => $this->unclearClass($exception),
            $isIn($refused) => match ($exception) {
                PurchaseFailedException::class => PurchaseRefusedException::class,
                InvalidRefundException::class => RefundRefusedException::class,
                default => PaymentRefusedException::class,
            },
            default => $exception,
        };

        return (new $class($message, $status ?? (is_numeric($code) ? (int) $code : 0)))->withGatewayCode($code);
    }

    /**
     * The exception for an answer that looks like a success and lacks what the document promises of one.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception what the step throws
     */
    protected function unclear(
        string $exception,
        string $message,
        int $status = 0
    ): PurchaseFailedException|InvalidPaymentException {
        return new ($this->unclearClass($exception))($message, $status);
    }

    /**
     * The exception for a refund the gateway made, whose answer has no state the document knows.
     */
    protected function unclearRefund(
        string|int $refundId,
        string $message = 'The gateway made the refund, and gave no clear state of it.'
    ): UnclearRefundException {
        return new UnclearRefundException($message)->withRefundId($refundId);
    }

    /**
     * How far a refund is that the gateway made, by the state it answered. Any other state is not finished.
     *
     * A state that says the refund failed is no refusal: the gateway has it, and may send it again.
     *
     * @param list<string> $done
     * @param list<string> $failed
     *
     * @throws UnclearRefundException with the id of the refund
     */
    protected function refundStatusOf(
        mixed $state,
        string|int $refundId,
        array $done = [],
        array $failed = []
    ): RefundStatus {
        $state = is_string($state) ? strtoupper($state) : '';

        if (in_array($state, $failed, true)) {
            throw new UnclearRefundException("The gateway made the refund, and answered that its state is $state.")
                ->withGatewayCode($state)
                ->withRefundId($refundId);
        }

        return in_array($state, $done, true) ? RefundStatus::DONE : RefundStatus::PENDING;
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     *
     * @return class-string<PurchaseFailedException|InvalidPaymentException>
     */
    private function unclearClass(string $exception): string
    {
        return match ($exception) {
            PurchaseFailedException::class => UnclearPurchaseException::class,
            InvalidRefundException::class => UnclearRefundException::class,
            default => UnclearPaymentException::class,
        };
    }
}
