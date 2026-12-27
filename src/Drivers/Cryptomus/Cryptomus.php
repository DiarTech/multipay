<?php

namespace Shetabit\Multipay\Drivers\Cryptomus;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;

class Cryptomus extends Driver implements Inquirable, Refundable
{
    use AsksGateway;

    public const string PURCHASE_URL = '/v1/payment';
    public const string VERIFICATION_URL = '/v1/payment/info';
    public const string REFUND_URL = '/v1/payment/refund';

    /**
     * The payment statuses of an invoice that has been paid: with the exact amount, or with more than that.
     *
     * @see https://doc.cryptomus.com/merchant-api/payments/payment-statuses
     */
    protected const PAID_STATUSES = ['paid', 'paid_over'];

    /**
     * The payment statuses of an invoice that will not be paid, or whose money went back.
     */
    private const array LOST_STATUSES = ['fail', 'cancel', 'refund_paid'];

    /**
     * The payment statuses that settle nothing yet: the chain has not confirmed the payment, or the gateway is at it.
     */
    private const array OPEN_STATUSES = [
        'process',
        'check',
        'confirm_check',
        'wrong_amount_waiting',
        'system_fail',
        'refund_process',
        'locked',
    ];

    /**
     * The answers to a refund that gives no money back. Not that only completed payments are refunded: a payment that was
     * refunded before is no completed one any more.
     */
    private const array REFUND_REFUSALS = ['Payment was not found'];

    protected Client $client;

    /**
     * The payment page of the invoice, handed out by the gateway on purchase.
     */
    protected string|null $paymentUrl = null;

    /**
     * Cryptomus constructor.
     * Construct the class with the relevant settings.
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Create an invoice on the gateway.
     *
     * The gateway answers an order id it knows with the invoice it has for it, which may be of another amount: the
     * purchase fails then, and needs another `orderId` detail.
     *
     * @see https://doc.cryptomus.com/merchant-api/payments/creating-invoice
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $data = [
            'amount' => $this->formatAmount($this->invoice->getAmount()),
            'currency' => $this->settings->currency,
            'order_id' => (string) ($this->invoice->getDetail('orderId') ?? $this->invoice->getUuid()),
            'url_return' => $this->settings->callbackUrl,
            'url_success' => $this->settings->callbackUrl,
        ];

        if (!empty($this->settings->webhookUrl)) {
            $data['url_callback'] = $this->settings->webhookUrl;
        }

        $result = $this->send($this->buildUrl(self::PURCHASE_URL), $data, PurchaseFailedException::class);

        if (!$this->isOfTheInvoice($result)) {
            throw new PurchaseFailedException('The gateway has an invoice of another amount for this order id.');
        }

        $this->invoice->transactionId($result['uuid']);
        $this->paymentUrl = $result['url'];

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     *
     * @throws InvalidPaymentException
     */
    public function pay(): RedirectionForm
    {
        if ($this->paymentUrl === null) {
            throw new InvalidPaymentException('The invoice has no payment page yet, purchase it first.');
        }

        return $this->redirectWithForm($this->paymentUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The gateway is asked for the invoice, which counts as paid once its payment status says so.
     *
     * @see https://doc.cryptomus.com/merchant-api/payments/payment-information
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $uuid = $this->invoice->getTransactionId();

        if (empty($uuid)) {
            throw new InvalidPaymentException('The invoice has no transaction id to verify.');
        }

        $result = $this->send(
            $this->buildUrl(self::VERIFICATION_URL),
            ['uuid' => (string) $uuid],
            InvalidPaymentException::class
        );

        $status = $result['payment_status'] ?? null;

        if (!in_array($status, self::PAID_STATUSES, true)) {
            throw $this->failure(
                InvalidPaymentException::class,
                sprintf('The invoice has not been paid, its payment status is [%s].', $status ?? 'unknown'),
                $status,
                self::LOST_STATUSES,
                self::OPEN_STATUSES
            );
        }

        $receipt = new Receipt('cryptomus', $result['uuid'])->detail($result);

        if (!$this->isOfTheInvoice($result)) {
            throw new AmountMismatchException($receipt);
        }

        return $receipt;
    }

    /**
     * Whether an invoice of the gateway is of the amount and the currency of the invoice.
     *
     * An invoice made only to verify may have no amount: there is nothing to compare then.
     *
     * @param array<array-key, mixed> $result
     */
    private function isOfTheInvoice(array $result): bool
    {
        $expected = (float) $this->invoice->getAmount();
        $amount = $result['amount'] ?? null;
        $currency = $result['currency'] ?? null;

        if ($expected <= 0) {
            return true;
        }

        return ($amount === null || (is_numeric($amount) && abs((float) $amount - $expected) < 0.000000005))
            && ($currency === null || strcasecmp((string) $currency, (string) $this->settings->currency) === 0);
    }

    /**
     * Ask the gateway about the invoice.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $result = $this->send(
            $this->buildUrl(self::VERIFICATION_URL),
            ['uuid' => $this->requireTransactionId()],
            InvalidPaymentException::class
        );

        $status = match ($result['payment_status'] ?? null) {
            // a refund that failed left the money where it was
            'paid', 'paid_over', 'refund_fail' => PaymentStatus::SETTLED,
            'process', 'check', 'confirm_check', 'wrong_amount_waiting' => PaymentStatus::PENDING,
            'fail', 'cancel' => PaymentStatus::FAILED,
            'refund_paid' => PaymentStatus::REFUNDED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('cryptomus', $status)->detail($result);
    }

    /**
     * Give the whole payment back, to the wallet in the `refundAddress` detail of the invoice.
     *
     * The merchant pays the commission, unless the `refundSubtract` detail is false: then it comes off the refund.
     *
     * The gateway only takes the request on, and tells how it went by inquiry(). Its page does not tell what it does
     * with the same request twice.
     *
     * @see https://doc.cryptomus.com/merchant-api/payments/refund
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $this->requireWholeRefund($amount);

        $uuid = $this->requireTransactionId(InvalidRefundException::class);
        $address = $this->invoice->getDetail('refundAddress');

        if (!is_string($address) || $address === '') {
            throw new InvalidRefundException('The "refundAddress" detail, the wallet of the payer, is missing.');
        }

        $result = $this->send($this->buildUrl(self::REFUND_URL), [
            'uuid' => $uuid,
            'address' => $address,
            'is_subtract' => (bool) ($this->invoice->getDetail('refundSubtract') ?? true),
        ], InvalidRefundException::class);

        // the inquiry tells later whether it was refunded
        return new Receipt('cryptomus', $uuid)->detail($result)->withRefundStatus(RefundStatus::PENDING);
    }

    public static function supportsPartialRefunds(): bool
    {
        return false;
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * The amount as the gateway takes it: a decimal string.
     *
     * A float is rounded to 8 decimals, the precision the gateway answers with itself, and sent without trailing
     * zeros, so the noise of float arithmetic (0.1 + 0.2 = 0.30000000000000004) never reaches the gateway. An
     * integer or a numeric string is sent as it is.
     */
    protected function formatAmount(int|float|string $amount): string
    {
        if (!is_float($amount)) {
            return (string) $amount;
        }

        return rtrim(rtrim(number_format($amount, 8, '.', ''), '0'), '.');
    }

    /**
     * Send a signed request to the gateway and hand back the result it answers with.
     *
     * The gateway expects the MD5 of the base64 encoded body followed by the API key as the signature, so the body
     * is encoded here, once, and sent exactly as it was signed.
     *
     * @see https://doc.cryptomus.com/merchant-api/request-format
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the gateway refuses
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    protected function send(string $url, array $data, string $exception): array
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_UNICODE);

        $response = $this->ask('POST', $url, [
            RequestOptions::BODY => $body,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'merchant' => $this->settings->merchantId,
                'sign' => md5(base64_encode($body).$this->settings->apiKey),
            ],
        ], $exception);

        $answer = json_decode((string) $response->getBody(), true);

        if ($response->getStatusCode() !== 200
            || !is_array($answer)
            || (int) ($answer['state'] ?? 1) !== 0
            || !is_array($answer['result'] ?? null)
        ) {
            $message = $this->errorMessage($answer);

            throw $this->failure(
                $exception,
                $message,
                $message,
                $exception === InvalidRefundException::class ? self::REFUND_REFUSALS : [],
                status: $response->getStatusCode()
            );
        }

        return $answer['result'];
    }

    /**
     * The reason the gateway gave for refusing a request.
     */
    protected function errorMessage(mixed $answer): string
    {
        if (is_array($answer) && is_string($answer['message'] ?? null) && $answer['message'] !== '') {
            return $answer['message'];
        }

        $errors = is_array($answer) && is_array($answer['errors'] ?? null) ? $answer['errors'] : [];
        $messages = [];

        foreach ($errors as $field => $fieldMessages) {
            foreach ((array) $fieldMessages as $message) {
                $messages[] = $field.': '.$message;
            }
        }

        return $messages === [] ? 'The gateway refused the request.' : implode('; ', $messages);
    }
}
