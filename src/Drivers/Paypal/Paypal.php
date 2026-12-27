<?php

namespace Shetabit\Multipay\Drivers\Paypal;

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
 * PayPal, with the orders and the captures of its REST API (version 2), read on 2026-12-26.
 *
 * @see https://developer.paypal.com/api/orders/v2/orders-capture
 * @see https://developer.paypal.com/api/payments/v2/captures-refund
 */
class Paypal extends Driver implements Inquirable, Refundable
{
    use AsksGateway;

    /**
     * The state of an order whose payment was taken, and the one of the payment itself.
     */
    private const string COMPLETED = 'COMPLETED';

    private const string PENDING = 'PENDING';

    /**
     * The states and errors of a payment that was not taken.
     */
    private const array REFUSALS = ['DECLINED', 'FAILED', 'RESOURCE_NOT_FOUND'];

    /**
     * The states and errors of a refund that gives no money back.
     */
    private const array REFUND_REFUSALS = ['CANCELLED', 'FAILED', 'REFUND_NOT_ALLOWED_AFTER_180_DAYS'];

    private const array SERVER_ERRORS = ['INTERNAL_SERVER_ERROR'];
    protected Client $client;

    /**
     * Paypal constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Purchase Invoice.
     *
     * @return string
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $params = $this->makeCheckoutParams();
        $accessToken = $this->getAccessToken(PurchaseFailedException::class);

        $response = $this->ask('POST', $this->getPurchaseUrl(), [
            'json' => $params,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => "Bearer $accessToken",
            ],
        ], PurchaseFailedException::class);
        $result = $this->fields($response);

        // handle possible errors
        if ($response->getStatusCode() !== 201 || empty($result['id'])) {
            throw new PurchaseFailedException($this->errorOf($result));
        }
        $this->invoice->transactionId($result['id']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $transactionId = $this->invoice->getTransactionId();
        $paymentUrl = $this->getPaymentUrl();

        $payUrl = $paymentUrl.$transactionId;

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The id of the order comes with the browser of the payer, so it only counts for an invoice without its own.
     *
     * An order can be complete while its payment was declined or waits for a review, so the state of the payment
     * decides. The same verification again gets the answer of the first one.
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $transactionId = $this->invoice->getTransactionId() ?? $this->getRequest()->input('token');

        if (!is_scalar($transactionId) || (string) $transactionId === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        $transactionId = (string) $transactionId;
        $accessToken = $this->getAccessToken(InvalidPaymentException::class);
        $verificationUrl = str_replace('{order_id}', rawurlencode($transactionId), $this->getVerificationUrl());

        $response = $this->ask('POST', $verificationUrl, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => "Bearer $accessToken",
                'PayPal-Request-Id' => 'capture-'.$transactionId,
                'Prefer' => 'return=representation',
            ],
        ], InvalidPaymentException::class);
        $result = $this->fields($response);

        // handle possible errors
        if (!in_array($response->getStatusCode(), [200, 201])) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->errorOf($result),
                $result['name'] ?? null,
                self::REFUSALS,
                self::SERVER_ERRORS
            );
        }

        $capture = $this->captureOf($result);
        // a completed order without the state of its payment does not tell whether the money was taken
        $status = $capture['status'] ?? (($result['status'] ?? null) === self::COMPLETED ? '' : $result['status'] ?? null);

        if (($result['status'] ?? null) !== self::COMPLETED || !in_array($status, $this->takenStates(), true)) {
            throw $this->failure(
                InvalidPaymentException::class,
                'Purchase not completed',
                $status,
                self::REFUSALS,
                ['', self::PENDING]
            );
        }

        $receipt = $this->createReceipt($result);

        if (isset($capture['id'])) {
            $receipt->detail('captureId', $capture['id']);
        }

        $this->requireAmountOf($receipt, $capture);

        // finalize verification
        return $receipt;
    }

    /**
     * Ask the gateway about the order of the invoice.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $id = $this->requireTransactionId();
        $accessToken = $this->getAccessToken(InvalidPaymentException::class);

        $response = $this->ask('GET', rtrim($this->getPurchaseUrl(), '/').'/'.rawurlencode($id), [
            'headers' => ['Authorization' => "Bearer $accessToken"],
        ], InvalidPaymentException::class);
        $order = $this->fields($response);

        if ($response->getStatusCode() !== 200) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->errorOf($order),
                $order['name'] ?? null,
                self::REFUSALS,
                self::SERVER_ERRORS
            );
        }

        $state = $order['status'] ?? null;

        if ($state === null) {
            throw new InvalidPaymentException('The gateway did not tell the state of the payment.');
        }

        if ($state === self::COMPLETED) {
            $state = $this->captureOf($order)['status'] ?? null;
        }

        $status = match ($state) {
            'CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED', self::PENDING => PaymentStatus::PENDING,
            'APPROVED' => PaymentStatus::PAID,
            self::COMPLETED => PaymentStatus::SETTLED,
            'VOIDED' => PaymentStatus::CANCELED,
            'DECLINED', 'FAILED' => PaymentStatus::FAILED,
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentStatus::REFUNDED,
            default => PaymentStatus::UNKNOWN,
        };

        return (new Inquiry('paypal', $status))->detail($order);
    }

    /**
     * Give the payment, or a part of it, back: within 180 days.
     *
     * The invoice needs the `captureId` detail of the receipt. With a `refundKey` detail, an own id for each refund,
     * the gateway does not make the same refund twice.
     *
     * A refund can stay pending: see `status` in the details of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $captureId = $this->invoice->getDetail('captureId');

        if (!is_scalar($captureId) || (string) $captureId === '') {
            throw new InvalidRefundException('The "captureId" of the receipt is missing.');
        }

        $accessToken = $this->getAccessToken(InvalidRefundException::class);
        $key = $this->invoice->getDetail('refundKey');
        // an empty object asks for the whole amount
        $data = $amount === null ? new \stdClass() : ['amount' => [
            'currency_code' => $this->settings->currency,
            'value' => $this->decimalOf($amount),
        ]];

        $response = $this->ask('POST', $this->getRefundUrl((string) $captureId), [
            'json' => $data,
            'headers' => [
                'Authorization' => "Bearer $accessToken",
                'Prefer' => 'return=representation',
                ...($key === null ? [] : ['PayPal-Request-Id' => (string) $key]),
            ],
        ], InvalidRefundException::class);
        $refund = $this->fields($response);
        $status = $refund['status'] ?? null;

        $isAccepted = in_array($response->getStatusCode(), [200, 201], true);

        if ($isAccepted
            && $this->isId($refund['id'] ?? null)
            && !in_array($status, [self::COMPLETED, self::PENDING, 'CANCELLED', 'FAILED'], true)
        ) {
            throw $this->unclearRefund($refund['id']);
        }

        if (!$isAccepted || !in_array($status, [self::COMPLETED, self::PENDING], true)
        ) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->errorOf($refund),
                $refund['details'][0]['issue'] ?? $status ?? $refund['name'] ?? null,
                self::REFUND_REFUSALS,
                self::SERVER_ERRORS
            );
        }

        return (new Receipt('paypal', $this->invoice->getReferenceId() ?? $captureId))
            ->detail($refund)
            ->withRefundStatus($status === self::COMPLETED ? RefundStatus::DONE : RefundStatus::PENDING);
    }

    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * The payment an order was paid with, or an empty array when the gateway did not tell it.
     *
     * @param array<array-key, mixed> $order
     *
     * @return array<array-key, mixed>
     */
    private function captureOf(array $order): array
    {
        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;

        return is_array($capture) ? $capture : [];
    }

    /**
     * The states of a payment that was taken: a refund that came later does not change that.
     *
     * @return list<string>
     */
    private function takenStates(): array
    {
        return [self::COMPLETED, 'PARTIALLY_REFUNDED'];
    }

    /**
     * Refuse the payment of another amount or currency than the one of the invoice.
     *
     * @param array<array-key, mixed> $capture
     *
     * @throws AmountMismatchException
     */
    private function requireAmountOf(Receipt $receipt, array $capture): void
    {
        $expected = (float) $this->invoice->getAmount();
        $value = $capture['amount']['value'] ?? null;
        $currency = $capture['amount']['currency_code'] ?? null;

        if ($expected <= 0 || $value === null || $currency === null) {
            return;
        }

        if ($this->decimalOf($value) !== $this->decimalOf($expected) || $currency !== $this->settings->currency) {
            throw new AmountMismatchException($receipt);
        }
    }

    /**
     * An amount as the gateway takes it: a decimal text, without the zeros no currency needs.
     */
    private function decimalOf(mixed $amount): string
    {
        return rtrim(rtrim(number_format((float) $amount, 3, '.', ''), '0'), '.');
    }

    /**
     * @param array<array-key, mixed> $result
     */
    private function errorOf(array $result): string
    {
        return isset($result['name'], $result['message'])
            ? $result['name'] . ': ' . $result['message']
            : 'Unknown error';
    }

    /**
     * Generate the payment's receipt
     */
    protected function createReceipt(array $result): Receipt
    {
        $receipt = new Receipt('paypal', $result['id']);
        $receipt->detail($result);

        return $receipt;
    }

    /**
     * Retrieve access token url
     */
    protected function getAccessTokenUrl() : string
    {
        if ($this->settings->mode == 'sandbox') {
            return $this->settings->sandboxAccessTokenUrl;
        }
        return $this->settings->accessTokenUrl;
    }

    /**
     * Retrieve purchase url
     */
    protected function getPurchaseUrl() : string
    {
        if ($this->settings->mode == 'sandbox') {
            return $this->settings->sandboxPurchaseUrl;
        }
        return $this->settings->purchaseUrl;
    }

    /**
     * Retrieve Payment url
     */
    protected function getPaymentUrl(): string
    {
        if ($this->settings->mode == 'sandbox') {
            return $this->settings->sandboxPaymentUrl;
        }
        return $this->settings->paymentUrl;
    }

    /**
     * Retrieve verification url
     */
    protected function getVerificationUrl() : string
    {
        if ($this->settings->mode == 'sandbox') {
            return $this->settings->sandboxVerificationUrl;
        }
        return $this->settings->verificationUrl;
    }

    /**
     * The refund service of a payment, which is next to the one of the orders.
     */
    protected function getRefundUrl(string $captureId): string
    {
        $base = str_replace('/v2/checkout/orders', '/v2/payments/captures', rtrim($this->getPurchaseUrl(), '/'));

        return $base.'/'.rawurlencode($captureId).'/refund';
    }

    protected function makeCheckoutParams():array
    {
        return [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'amount' => [
                        'currency_code' => $this->settings->currency,
                        'value' => $this->invoice->getAmount(),
                    ]
                ]
            ],
            'application_context' => [
//                "landing_page" => "LOGIN",
                'shipping_preference' => 'NO_SHIPPING',
                'return_url' => $this->settings->callbackUrl,
                'cancel_url' => $this->settings->callbackUrl,
            ],
        ];
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without a token
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    protected function getAccessToken(string $exception = InvalidPaymentException::class) : string
    {
        $authorization = 'Basic ' . base64_encode($this->settings->clientId . ':' . $this->settings->clientSecret);

        $result = $this->fields($this->ask('POST', $this->getAccessTokenUrl(), [
            'form_params' => [
                'grant_type' => 'client_credentials',
            ],
            'headers' => [
                'Authorization' => $authorization,
                'Content-Type' => 'application/x-www-form-urlencoded'
            ],
        ], $exception));

        if (empty($result['access_token']) || !is_string($result['access_token'])) {
            throw new $exception('The gateway gave no access token.');
        }

        return $result['access_token'];
    }
}
