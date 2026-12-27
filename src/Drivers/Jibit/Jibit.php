<?php
namespace Shetabit\Multipay\Drivers\Jibit;

use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Contracts\RefundInquirable;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RefundInquiry;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

/**
 * Jibit, with the services of its document (PPG 3.2.0, 2025-06-10), read on 2026-12-26.
 *
 * @see https://napi.jibit.ir/ppg/v3/static/docs/index.html
 */
class Jibit extends Driver implements Inquirable, Refundable, Reversible, RefundInquirable
{
    use HasIranCurrency;
    use SortsAnswers;

    /**
     * What tells that the payment failed and its money goes back, or that it does not exist.
     */
    private const array PAYMENT_REFUSALS = ['FAILED', 'purchase.not_found', 'purchase.already_reversed'];

    /**
     * What tells that a refund was not accepted. `purchase.invalid_state` is not among them: the money may have been given
     * back before.
     */
    private const array REFUND_REFUSALS = [
        'purchase.not_found',
        'refund.not_supported',
        'balances.not_enough',
        'daily_limitation.reached',
        'payment_id.not_enabled',
        'clientReferenceNumber_or_purchaseId.are_required',
        'transfers.0.amount.not_enough_for_ach',
        'transfers.0.amount.exceeded_maximum_for_ach',
        'transfers.0.amount.not_enough_for_normal',
        'transfers.0.amount.exceeded_maximum_for_normal',
    ];

    /**
     * The states of a refund that is on its way.
     */
    private const array PENDING_REFUNDS = [
        'INITIALIZED',
        'IN_PROGRESS',
        'CORE_SUBMITTED',
        'DESTINATION_IDENTIFIED',
        'FEE_COMPUTED',
        'ON_HOLD',
        'ON_HOLD_BALANCES_NOT_ENOUGH',
        'ON_HOLD_WAIT_FOR_MANUAL_SUBMISSION',
        'ON_HOLD_WAIT_FOR_VERIFY',
        'RETRYING',
    ];

    /**
     * The states of a refund that did not arrive. None of them is told as a final one: the gateway can send a failed refund
     * again, and its document does not say what becomes of a cancelled one.
     */
    private const array FAILED_REFUNDS = ['FAILED', 'MANUALLY_FAILED', 'CANCELLING', 'CANCELLED'];

    /**
     * What tells that a reversal was not accepted. `purchase.refunded` and `purchase.invalid_state` are not among them: the
     * money may have been given back before.
     */
    private const array REVERSAL_REFUSALS = [
        'FAILED',
        'NOT_REVERSIBLE',
        'reverse.is_not_enabled',
        'reverse.not_supported',
        'purchase.not_found',
        'purchase.not_reversible',
    ];

    /**
     * What tells that the gateway does not know either.
     */
    private const array UNCLEAR_CODES = ['UNKNOWN', 'server.error', 'transfer.already_exists', 'too_many_requests'];
    /**
     * Jibit client
     */
    protected JibitClient $jibit;

    /**
     * Payment URL
     */
    protected string|null $paymentUrl = null;

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->jibit = new JibitClient(
            $this->settings->apiKey,
            $this->settings->apiSecret,
            $this->settings->apiPaymentUrl,
            $this->settings->tokenStoragePath,
            $this->newHttpClient()
        );
    }

    /**
     * Purchase invoice
     *
     * @throws PurchaseFailedException
     */
    public function purchase() : string|int|null
    {
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $mobile = $this->invoice->getDetail('payerMobileNumber') ?? $this->invoice->getDetail('mobile');
        $wage = $this->invoice->getDetail('wage');
        $additionalData = $this->invoice->getDetail('additionalData');

        $requestResult = $this->jibit->paymentRequest(
            $amount,
            $this->invoice->getUuid(),
            $this->invoice->getDetail('userIdentifier') ?? $mobile,
            $this->settings->callbackUrl,
            'IRR',
            $this->invoice->getDetail('description') ?? $this->settings->description ?? null,
            // Jibit takes a JSON object, also when the array is empty or a list
            is_array($additionalData) ? (object) $additionalData : $additionalData,
            [
                'wage' => $wage === null ? null : $this->convertAmountToRial($wage),
                'payerMobileNumber' => $mobile,
                'checkPayerMobileNumber' => $this->invoice->getDetail('checkPayerMobileNumber'),
                'payerCardNumber' => $this->invoice->getDetail('payerCardNumber'),
                'payerCardNumbers' => $this->invoice->getDetail('payerCardNumbers'),
                'payerNationalCode' => $this->invoice->getDetail('payerNationalCode'),
                'switching' => $this->invoice->getDetail('switching'),
            ]
        );

        if (! empty($requestResult['pspSwitchingUrl'])) {
            $this->paymentUrl = $requestResult['pspSwitchingUrl'];
        }

        if (empty($requestResult['purchaseId'])) {
            throw $this->failureOf(
                PurchaseFailedException::class,
                $requestResult,
                'درگاه شناسه‌ای برای پرداخت برنگرداند.',
                $this->errorsOf($requestResult)
            );
        }

        $purchaseId = $requestResult['purchaseId'];
        $referenceNumber = $requestResult['clientReferenceNumber'] ?? $this->invoice->getUuid();

        $this->invoice->detail('referenceNumber', $referenceNumber);
        $this->invoice->transactionId($purchaseId);

        return $purchaseId;
    }

    /**
     * Pay invoice
     */
    public function pay() : RedirectionForm
    {
        $url = $this->paymentUrl;

        return $this->redirectWithForm($url, [], 'GET');
    }

    /**
     * Verify payment
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $purchaseId = $this->requireTransactionId();

        $requestResult = $this->attempt(
            fn (): mixed => $this->jibit->paymentVerify($purchaseId),
            InvalidPaymentException::class
        );
        $status = $requestResult['status'] ?? null;

        if ($status === 'ALREADY_VERIFIED'
            || in_array('payment.already_verified', $this->errorsOf($requestResult), true)
        ) {
            throw new PreviouslyVerifiedException('پرداخت قبلا تایید شده است.');
        }

        if ($status !== 'SUCCESSFUL') {
            throw $this->failureOf(
                InvalidPaymentException::class,
                $requestResult,
                'Payment encountered an issue.',
                self::PAYMENT_REFUSALS
            );
        }

        $receipt = new Receipt('jibit', $purchaseId);

        try {
            $purchase = $this->purchaseOf($this->jibit->getOrderById($purchaseId), $purchaseId);
        } catch (PurchaseFailedException) {
            // the payment is verified by now, so a failed lookup of its card must not fail it
            $purchase = [];
        }

        $card = $purchase['pspMaskedCardNumber'] ?? null;

        $receipt->detail('payerCard', is_string($card) ? $card : '');
        $receipt->withFacts($this->factsOf($purchase));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
    }

    /**
     * Ask the gateway for the state of the payment.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $purchaseId = $this->requireTransactionId();
        $result = $this->attempt(
            fn (): mixed => $this->jibit->getOrderById($purchaseId),
            InvalidPaymentException::class
        );
        $purchase = $this->purchaseOf($result, $purchaseId);

        if ($purchase === []) {
            throw $this->failureOf(InvalidPaymentException::class, $result, 'پرداخت در درگاه یافت نشد.', []);
        }

        $status = match ($purchase['state'] ?? null) {
            'IN_PROGRESS' => PaymentStatus::PENDING,
            'READY_TO_VERIFY' => PaymentStatus::PAID,
            'SUCCESS', 'MANUALLY_SUCCESS' => ($purchase['refunded'] ?? false) === true
                ? PaymentStatus::REFUNDED
                : PaymentStatus::SETTLED,
            'REVERSED' => PaymentStatus::REFUNDED,
            'FAILED', 'EXPIRED' => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('jibit', $status)->detail($purchase)->withFacts($this->factsOf($purchase));
    }

    /**
     * Give the verified payment or a part of it back.
     *
     * The gateway takes no key that keeps a refund from being done twice. After an unclear answer, look at the
     * `refundableAmount` of the inquiry before you ask again.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $purchaseId = $this->requireTransactionId(InvalidRefundException::class);
        $rials = $amount === null ? null : (int) round((float) $this->convertAmountToRial($amount));
        $result = $this->attempt(
            fn (): mixed => $this->jibit->refund($purchaseId, $rials),
            InvalidRefundException::class
        );

        if (!is_scalar($result['refundId'] ?? null)) {
            throw $this->failureOf(
                InvalidRefundException::class,
                $result,
                'خطا در هنگام استرداد تراکنش رخ داده است.',
                self::REFUND_REFUSALS
            );
        }

        // `refundId` is the id of the purchase, the same for every refund of it
        $refundId = (string) ($this->isId($result['transferId'] ?? null) ? $result['transferId'] : $result['refundId']);
        // the refund is a transfer, and its state is mostly not in this answer
        $status = $this->refundStatusOf(
            $result['state'] ?? null,
            $refundId,
            ['TRANSFERRED'],
            self::FAILED_REFUNDS
        );

        return new Receipt('jibit', $refundId)->detail($result)->withRefundStatus($status);
    }

    /**
     * Ask the gateway for the state of one refund of the payment.
     *
     * The gateway lists all refunds of a purchase, and only the `transferId` of the answer to the refund tells which one is
     * meant. The id of the purchase does not, even when the list has a single refund: the one meant may be missing in it.
     * The receipt has the id of the purchase only when the gateway told no `transferId`.
     *
     * A failed or a cancelled refund is an unclear one, with its state as the gateway code: it may be sent again.
     *
     * @throws InvalidRefundException
     */
    public function inquireRefund(string|int|null $refundId = null): RefundInquiry
    {
        $purchaseId = $this->requireTransactionId(InvalidRefundException::class);

        if (!$this->isId($refundId)) {
            throw new InvalidRefundException('The inquiry of a refund needs the id of the refund.');
        }

        $refundId = (string) $refundId;

        if ($refundId === $purchaseId) {
            throw new InvalidRefundException('The inquiry of a refund needs the id of the refund, not of the purchase.');
        }

        $result = $this->attempt(
            fn (): mixed => $this->jibit->getRefunds($purchaseId),
            InvalidRefundException::class
        );

        if (!is_array($result['transfers'] ?? null)) {
            throw $this->failureOf(InvalidRefundException::class, $result, 'استرداد در درگاه یافت نشد.', []);
        }

        $transfer = $this->transferOf($result['transfers'], $refundId, $purchaseId);

        if ($transfer === []) {
            throw $this->unclearRefund($refundId, 'The gateway does not list the refund, or lists it more than once.');
        }

        $state = $transfer['state'] ?? null;

        if (!in_array($state, ['TRANSFERRED', ...self::PENDING_REFUNDS, ...self::FAILED_REFUNDS], true)) {
            throw $this->unclearRefund($refundId)->withGatewayCode(is_string($state) ? $state : null);
        }

        $status = $this->refundStatusOf($state, $refundId, ['TRANSFERRED'], self::FAILED_REFUNDS);

        return new RefundInquiry('jibit', $refundId, $status)->detail($transfer);
    }

    /**
     * Jibit gives a part of a payment back too.
     */
    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Take the whole payment back. Jibit has to open this service for the merchant first.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $purchaseId = $this->requireTransactionId(InvalidRefundException::class);
        $result = $this->attempt(
            fn (): mixed => $this->jibit->reverse($purchaseId),
            InvalidRefundException::class
        );

        // a payment that was reversed before is what was asked for
        if (!in_array($result['status'] ?? null, ['SUCCESSFUL', 'ALREADY_REVERSED'], true)
            && !in_array('purchase.already_reversed', $this->errorsOf($result), true)
        ) {
            throw $this->failureOf(
                InvalidRefundException::class,
                $result,
                'خطا در هنگام برگشت تراکنش رخ داده است.',
                self::REVERSAL_REFUSALS
            );
        }

        return new Receipt('jibit', $purchaseId)->detail($result);
    }

    /**
     * The document tells no time limit.
     */
    public static function reversalMinutes(): int|null
    {
        return null;
    }

    /**
     * Do a request of the client, which fails every one of them with a PurchaseFailedException.
     *
     * @param \Closure(): mixed                     $request
     * @param class-string<InvalidPaymentException> $exception
     *
     * @throws InvalidPaymentException
     */
    private function attempt(\Closure $request, string $exception): array
    {
        try {
            $result = $request();
        } catch (PurchaseFailedException $purchaseFailed) {
            throw new $exception($purchaseFailed->getMessage(), $purchaseFailed->getCode(), $purchaseFailed);
        }

        return is_array($result) ? $result : [];
    }

    /**
     * The codes of the errors in an answer.
     *
     * @return list<string>
     */
    private function errorsOf(mixed $result): array
    {
        $errors = is_array($result) && is_array($result['errors'] ?? null) ? $result['errors'] : [];

        return array_values(array_filter(array_column($errors, 'code'), is_string(...)));
    }

    /**
     * The exception for an answer that is no success, by the first of its errors or by its status.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param list<string>                                                  $refusals
     */
    private function failureOf(
        string $exception,
        mixed $result,
        string $message,
        array $refusals
    ): PurchaseFailedException|InvalidPaymentException {
        $errors = $this->errorsOf($result);
        $status = is_array($result) ? $result['status'] ?? null : null;

        return $this->failure(
            $exception,
            $errors === [] ? $message : implode("\n", $errors),
            $errors[0] ?? (is_scalar($status) ? (string) $status : null),
            array_values(array_diff($refusals, self::UNCLEAR_CODES)),
            self::UNCLEAR_CODES
        );
    }

    /**
     * The facts of a purchase of the order lookup.
     */
    private function factsOf(array $purchase): PaymentFacts
    {
        return PaymentFacts::read(
            amount: $purchase['amount'] ?? null,
            referenceNumber: $purchase['pspRrn'] ?? null,
            cardNumber: $purchase['pspMaskedCardNumber'] ?? null,
            cardHash: $purchase['pspHashedCardNumber'] ?? null,
            fee: $purchase['fee'] ?? null,
            paidAt: $purchase['verifiedAt'] ?? null,
        );
    }

    /**
     * The one transfer with the given id.
     */
    private function transferOf(array $transfers, string $refundId, string $purchaseId): array
    {
        $found = array_values(array_filter(
            $transfers,
            static function (mixed $transfer) use ($refundId, $purchaseId): bool {
                // the document writes it in both ways
                $id = is_array($transfer) ? $transfer['transferID'] ?? $transfer['transferId'] ?? null : null;
                $purchase = is_array($transfer) ? $transfer['refundId'] ?? $purchaseId : null;

                return is_scalar($purchase) && (string) $purchase === $purchaseId
                    && is_scalar($id) && (string) $id === $refundId;
            }
        ));

        return count($found) === 1 ? $found[0] : [];
    }

    /**
     * The purchase with the given id, out of the purchases the order lookup lists.
     */
    private function purchaseOf(mixed $order, string $purchaseId): array
    {
        $purchases = is_array($order) && is_array($order['elements'] ?? null) ? $order['elements'] : [];

        return array_find(
            $purchases,
            static fn (mixed $purchase): bool => is_array($purchase)
                && is_scalar($purchase['purchaseId'] ?? null)
                && (string) $purchase['purchaseId'] === $purchaseId
        ) ?? [];
    }
}
