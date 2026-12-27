<?php

namespace Shetabit\Multipay\Drivers\Stripe;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;

/**
 * Stripe Checkout, with the pages of its API reference (version 2026-12-16.endive), read on 2026-12-26.
 *
 * Every amount is in the smallest unit of the currency, like the cents of a dollar, the same as Stripe takes it.
 *
 * @see https://docs.stripe.com/api/checkout/sessions/object
 * @see https://docs.stripe.com/api/refunds/create
 */
class Stripe extends Driver implements Inquirable, Refundable
{
    use AsksGateway;

    /**
     * The errors of a refund that gives no money back.
     *
     * @see https://docs.stripe.com/error-codes
     */
    private const array REFUND_REFUSALS = ['balance_insufficient', 'charge_disputed', 'refund_disputed_payment'];

    /**
     * Another request with the same key is still running.
     */
    private const string IN_PROGRESS = 'idempotency_key_in_use';
    protected Client $client;
    protected string $checkoutUrl;
    protected string $checkoutSessionId;

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;

        $this->client = $this->newHttpClient([
            'base_uri' => 'https://api.stripe.com/v1/',
            'auth' => [$this->settings->secret, ''],
        ]);
    }

    public function purchase(): string
    {
        $response = $this->ask('POST', 'checkout/sessions', [
            'form_params' => [
                'payment_method_types[]' => 'card',
                'line_items[0][price_data][currency]' => $this->settings->currency ?? 'usd',
                'line_items[0][price_data][unit_amount]' => $this->invoice->getAmount(),
                'line_items[0][price_data][product_data][name]' => 'Order #' . uniqid(),
                'line_items[0][quantity]' => 1,
                'mode' => 'payment',
                'success_url' => $this->settings->success_url . '?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $this->settings->cancel_url . '?session_id={CHECKOUT_SESSION_ID}',
            ],
        ], PurchaseFailedException::class);

        $data = (object) $this->fields($response);

        if (!isset($data->id) || !isset($data->url)) {
            throw new PurchaseFailedException('خطا در دریافت اطلاعات پرداخت Stripe');
        }

        $this->invoice->transactionId($data->id);
        $this->checkoutUrl = $data->url;
        $this->checkoutSessionId = $data->id;

        return $data->id;
    }

    public function pay(): RedirectionForm
    {
        return new RedirectionForm($this->checkoutUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The id of the session comes with the browser of the payer, so it only counts for an invoice without its own.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $sessionId = $this->invoice->getTransactionId() ?? $this->getRequest()->input('session_id');

        if (!is_scalar($sessionId) || empty($sessionId)) {
            throw new InvalidPaymentException('Session ID یافت نشد.');
        }

        $session = $this->session((string) $sessionId);

        if (($session['payment_status'] ?? '') !== 'paid') {
            // nothing more happens to an expired session, while the payment of a complete one may still go through
            throw $this->failure(
                InvalidPaymentException::class,
                'پرداخت موفق نبود.',
                $session['status'] ?? null,
                ['expired'],
                ['complete']
            );
        }

        $receipt = $this->createReceipt($session['payment_intent'] ?? $session['id'])->detail([
            'session_id' => $session['id'] ?? null,
            'payment_intent' => $session['payment_intent'] ?? null,
            'amount_total' => $session['amount_total'] ?? null,
            'currency' => $session['currency'] ?? null,
        ]);

        $this->requireAmountOf($receipt, $session);

        return $receipt;
    }

    /**
     * Ask the gateway about the session of the invoice.
     *
     * A session does not tell about its refunds.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $session = $this->session($this->requireTransactionId());

        if (!isset($session['payment_status'])) {
            throw new InvalidPaymentException('The gateway did not tell the state of the payment.');
        }

        $status = match ([$session['status'] ?? null, $session['payment_status']]) {
            ['complete', 'paid'] => PaymentStatus::SETTLED,
            ['open', 'unpaid'], ['complete', 'unpaid'] => PaymentStatus::PENDING,
            ['expired', 'unpaid'] => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        return (new Inquiry('stripe', $status))->detail($session);
    }

    /**
     * Give the payment, or a part of it, back.
     *
     * The invoice needs the reference id of the receipt. With a `refundKey` detail, an own id for each refund, the
     * gateway answers the same request again as it did the first time, for at least 24 hours.
     *
     * A refund can stay pending, for example until the balance of the account has the money: see `status` in the
     * details of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $paymentIntent = (string) $this->requireReferenceId(InvalidRefundException::class);
        $key = $this->invoice->getDetail('refundKey');
        $form = ['payment_intent' => $paymentIntent];

        if ($amount !== null) {
            $form['amount'] = $amount;
        }

        $refund = $this->fields($this->ask('POST', 'refunds', [
            'form_params' => $form,
            'headers' => $key === null ? [] : ['Idempotency-Key' => (string) $key],
        ], InvalidRefundException::class));

        $error = is_array($refund['error'] ?? null) ? $refund['error'] : [];
        $status = $refund['status'] ?? null;

        if ($error === []
            && $this->isId($refund['id'] ?? null)
            && !in_array($status, ['succeeded', 'pending', 'requires_action', 'failed', 'canceled'], true)
        ) {
            throw $this->unclearRefund($refund['id']);
        }

        if ($error !== [] || !in_array($status, ['succeeded', 'pending', 'requires_action'], true)) {
            throw $this->failure(
                InvalidRefundException::class,
                $error['message'] ?? $refund['failure_reason'] ?? 'The refund failed.',
                $error['code'] ?? $status,
                ['failed', 'canceled', ...self::REFUND_REFUSALS],
                [self::IN_PROGRESS]
            );
        }

        return $this->createReceipt($paymentIntent)
            ->detail($refund)
            ->withRefundStatus($status === 'succeeded' ? RefundStatus::DONE : RefundStatus::PENDING);
    }

    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Retrieve a session of the gateway.
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidPaymentException
     */
    private function session(string $id): array
    {
        $session = $this->fields(
            $this->ask('GET', 'checkout/sessions/'.rawurlencode($id), [], InvalidPaymentException::class)
        );

        if (isset($session['error'])) {
            throw new InvalidPaymentException($session['error']['message'] ?? 'پرداخت موفق نبود.');
        }

        return $session;
    }

    /**
     * Refuse the payment of another amount or currency than the one of the invoice.
     *
     * @param array<array-key, mixed> $session
     *
     * @throws AmountMismatchException
     */
    private function requireAmountOf(Receipt $receipt, array $session): void
    {
        $expected = (float) $this->invoice->getAmount();
        $currency = strtolower((string) ($this->settings->currency ?? 'usd'));

        if ($expected <= 0 || !isset($session['amount_total'], $session['currency'])) {
            return;
        }

        if ((float) $session['amount_total'] !== $expected || strtolower((string) $session['currency']) !== $currency) {
            throw new AmountMismatchException($receipt);
        }
    }

    protected function createReceipt(string|int $refId): Receipt
    {
        return new Receipt('stripe', $refId);
    }
}
