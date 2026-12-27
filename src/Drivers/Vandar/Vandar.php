<?php

namespace Shetabit\Multipay\Drivers\Vandar;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearRefundException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Vandar, with the services of its document (Postman collection of 2026-12-01), read on 2026-12-26.
 *
 * @see https://docs.vandar.io/
 */
class Vandar extends Driver implements Inquirable, Refundable
{
    use AsksGateway;
    use HasIranCurrency;
    /**
     * Vandar Client.
     */
    protected Client $client;

    public const string PURCHASE_URL = '/api/v3/send';
    public const string PAYMENT_URL = '/v3/';
    public const string VERIFICATION_URL = '/api/v3/verify';
    public const string INQUIRY_URL = '/api/v3/transaction';
    public const string REFUND_URL = '/v3/business/%s/transaction/%s/refund';

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        'IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED',
        'IPG_DAILY_TRANSACTION_COUNT_LIMIT_EXCEEDED',
        'IPG_DAILY_TRANSACTION_AMOUNT_LIMIT_EXCEEDED',
    ];

    /**
     * The codes of a refund that was not accepted, and that can not have been made before either.
     *
     * An http status alone is none of them: a proxy can answer with one after the gateway took the refund. Neither are
     * the codes that a refund may get when it is repeated after a lost answer: the number was used, the money of the
     * payment or of the wallet is gone, or the payment has another state.
     */
    private const array REFUND_REFUSALS = [
        'refund_amount_below_minimum',
        'refund_amount_exceeds_transaction',
        'refund_unsupported_port',
        'refund_transaction_not_found',
    ];

    /**
     * The codes of a service that failed while it was working on the refund.
     */
    private const array REFUND_UNCLEAR = ['refund_fee_calculation_failed', 'refund_service_error', 'server_error'];

    /**
     * The document shows only PENDING, and no list of the states.
     */
    private const array FAILED_REFUND_STATES = ['FAILED', 'REJECTED', 'CANCELED', 'CANCELLED'];

    const PAYMENT_STATUS_FAILED = 'FAILED';
    const PAYMENT_STATUS_OK = 'OK';

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Retrieve data from details using its name.
     *
     * @return string
     */
    private function extractDetails(string $name) : mixed
    {
        return empty($this->invoice->getDetails()[$name]) ? null : $this->invoice->getDetails()[$name];
    }

    /**
     * @return string
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $mobile = $this->extractDetails('mobile');
        $description = $this->extractDetails('description');
        $nationalCode = $this->extractDetails('national_code');
        $validCard = $this->extractDetails('valid_card_number');
        $factorNumber = $this->extractDetails('factorNumber');

        $data = [
            'api_key' => $this->settings->merchantId,
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'callback_url' => $this->settings->callbackUrl,
            'description' => $description,
            'mobile_number' => $mobile,
            'national_code' => $nationalCode,
            'valid_card_number' => $validCard,
            'factorNumber' => $factorNumber,
        ];

        $responseBody = $this->fields($this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class));

        if (!$this->isSuccessful($responseBody) || empty($responseBody['token'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                $this->errorOf($responseBody) ?? 'خطای ناشناخته ای رخ داده است.',
                $this->codeOf($responseBody),
                self::PURCHASE_REFUSALS
            );
        }

        $this->invoice->transactionId($responseBody['token']);

        return $this->invoice->getTransactionId();
    }

    public function pay(): RedirectionForm
    {
        $url = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($url, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The gateway answers a verification only once. When its answer is lost, inquiry() tells whether it was verified.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $callbackToken = $this->getRequest()->get('token');
        $paymentStatus = $this->getRequest()->get('payment_status');
        $token = (string) $this->invoice->getTransactionId();

        // the callback has to be about the token of the purchase
        if ($token !== '' && is_scalar($callbackToken) && (string) $callbackToken !== $token) {
            $this->notVerified('نشانه بازگشتی از درگاه با نشانه پرداخت مطابقت ندارد.');
        }

        if ($token === '') {
            $token = is_scalar($callbackToken) ? (string) $callbackToken : '';
        }

        if ($paymentStatus == self::PAYMENT_STATUS_FAILED) {
            $this->notVerified('پرداخت با شکست مواجه شد.');
        }

        $responseBody = $this->fields($this->send(self::VERIFICATION_URL, [
            'api_key' => $this->settings->merchantId,
            'token' => $token,
        ], InvalidPaymentException::class));

        if (!$this->isSuccessful($responseBody)) {
            $this->notVerified($this->errorOf($responseBody), $responseBody['status'] ?? 0);
        }

        $receipt = $this->createReceipt($token);

        $receipt->detail([
            'amount' => $responseBody['amount'] ?? null,
            'realAmount' => $responseBody['realAmount'] ?? null,
            'wage' => $responseBody['wage'] ?? null,
            'cardNumber' => $responseBody['cardNumber'] ?? null,
            'transId' => $responseBody['transId'] ?? null,
            'cid' => $responseBody['cid'] ?? null,
            'paymentDate' => $responseBody['paymentDate'] ?? null,
        ]);
        $receipt->withFacts($this->factsOf($responseBody));

        if ($receipt->getFacts()->amount === null) {
            throw $this->unclear(InvalidPaymentException::class, 'درگاه مبلغ تراکنش را اعلام نکرد.');
        }

        // a payer who bears the fee pays more than the amount of the invoice
        $this->requireInvoiceAmount($receipt, true);

        return $receipt;
    }

    /**
     * Ask the gateway for the state of the payment, which never replaces verify().
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $responseBody = $this->fields($this->send(self::INQUIRY_URL, [
            'api_key' => $this->settings->merchantId,
            'token' => $this->requireTransactionId(),
        ], InvalidPaymentException::class));

        $status = match ((int) ($responseBody['code'] ?? 0)) {
            1 => PaymentStatus::PAID,
            2 => PaymentStatus::SETTLED,
            3, 4 => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        if ($status === PaymentStatus::UNKNOWN && !$this->isSuccessful($responseBody)) {
            $this->notVerified($this->errorOf($responseBody), $responseBody['status'] ?? 0);
        }

        return new Inquiry('vandar', $status)
            ->detail($responseBody)
            ->withFacts($this->factsOf($responseBody));
    }

    /**
     * Give the payment or a part of it, from 10,000 rials, back from the wallet of the merchant.
     *
     * The refund is a service of the business and not of the gateway: it takes the `business` (its English name in the
     * panel) and an `accessToken`, which lives for 5 days and has to be renewed by the application. The invoice needs
     * the `transId` detail of the receipt. A `refundKey` detail goes along as the unique number of the refund, so the
     * gateway does not give the money back twice.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        foreach (['accessToken', 'business'] as $setting) {
            if (empty($this->settings->$setting)) {
                throw new InvalidRefundException("The \"$setting\" setting of Vandar is missing.");
            }
        }

        $transactionId = $this->invoice->getDetail('transId');

        if (!is_scalar($transactionId) || (string) $transactionId === '') {
            throw new InvalidRefundException('The "transId" of the receipt is missing.');
        }

        $data = array_filter([
            'amount' => $amount === null ? null : (string) (int) round((float) $this->convertAmountToRial($amount)),
            'payment_number' => $this->invoice->getDetail('refundKey'),
            'description' => $this->invoice->getDetail('refundDescription'),
        ], static fn (mixed $value): bool => $value !== null);

        $path = sprintf(
            self::REFUND_URL,
            rawurlencode($this->settings->business),
            rawurlencode((string) $transactionId)
        );
        $response = $this->ask('POST', rtrim($this->settings->apiBaseUrl ?? 'https://api.vandar.io', '/') . $path, [
            // an empty list would not be the object the gateway reads
            'json' => (object) $data,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->settings->accessToken,
            ],
        ], InvalidRefundException::class);

        $responseBody = $this->fields($response);
        $refund = $responseBody['data']['results'][0] ?? null;

        if (!$this->isSuccessful($responseBody) || !is_array($refund) || !is_scalar($refund['id'] ?? null)) {
            throw $this->isSuccessful($responseBody)
                ? new UnclearRefundException('درگاه استرداد را پذیرفت اما شناسه آن را نداد.')
                : $this->failure(
                    InvalidRefundException::class,
                    $this->errorOf($responseBody) ?? 'خطا در هنگام استرداد تراکنش رخ داده است.',
                    $this->codeOf($responseBody),
                    self::REFUND_REFUSALS,
                    self::REFUND_UNCLEAR,
                    $this->codeOf($responseBody) === null ? $response->getStatusCode() : null
                );
        }

        $status = $this->refundStatusOf(
            $refund['status'] ?? null,
            (string) $refund['id'],
            failed: self::FAILED_REFUND_STATES
        );

        return $this->createReceipt((string) $refund['id'])->detail($refund)->withRefundStatus($status);
    }

    /**
     * Vandar gives a part of a payment back too.
     */
    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Combine the configured base url with a relative endpoint path, in the configured version of the gateway.
     */
    protected function buildUrl(string $path): string
    {
        $version = $this->settings->version ?? 'v3';

        return rtrim($this->settings->normalBaseUrl, '/') . str_replace('/v3/', "/$version/", $path);
    }

    /**
     * Send the given data to the payment gateway.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $path, array $data, string $exception): ResponseInterface
    {
        return $this->ask('POST', $this->buildUrl($path), [
            'json' => $data,
            'headers' => ['Accept' => 'application/json'],
        ], $exception);
    }

    /**
     * Whether the gateway did what it was asked.
     */
    private function isSuccessful(array $body): bool
    {
        return in_array($body['status'] ?? null, [1, '1'], true);
    }

    /**
     * The documented name of the error in an answer.
     */
    private function codeOf(array $body): string|null
    {
        return is_string($body['code'] ?? null) && $body['code'] !== '' ? $body['code'] : null;
    }

    /**
     * The message of the error in an answer, of which the gateway has a few shapes.
     */
    private function errorOf(array $body): string|null
    {
        foreach (['errors', 'error', 'message'] as $key) {
            $error = $body[$key] ?? null;

            while (is_array($error)) {
                $error = array_pop($error);
            }

            if (is_string($error) && $error !== '') {
                return $error;
            }
        }

        return null;
    }

    /**
     * The facts of a verification or an inquiry.
     */
    private function factsOf(array $body): PaymentFacts
    {
        return PaymentFacts::read(
            amount: $body['amount'] ?? null,
            referenceNumber: $body['refnumber'] ?? null,
            cardNumber: $body['cardNumber'] ?? null,
            cardHash: $body['cid'] ?? null,
            fee: $body['wage'] ?? null,
            paidAt: $body['paymentDate'] ?? null,
        );
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('vandar', $referenceId);
    }

    /**
     * @param $message
     * @throws \Shetabit\Multipay\Exceptions\InvalidPaymentException
     */
    protected function notVerified(string|null $message, int|string $status = 0) : never
    {
        if (empty($message)) {
            throw new InvalidPaymentException('خطای ناشناخته ای رخ داده است.', (int)$status);
        }
        throw new InvalidPaymentException($message, (int)$status);
    }
}
