<?php

namespace Shetabit\Multipay\Drivers\Shepa;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Shepa, with the services of its page for the rial gateway (changed on 2025-09-13), read on 2026-12-26.
 *
 * The gateway tells its errors in words and without codes, so none of them is taken as a refusal.
 *
 * @see https://shepa.com/doc/rial-gateway/
 */
class Shepa extends Driver implements Refundable
{
    use AsksGateway;
    use HasIranCurrency;

    public const string PURCHASE_URL = '/api/v1/token';
    public const string PAYMENT_URL = '/v1/';
    public const string VERIFICATION_URL = '/api/v1/verify';
    public const string REFUND_URL = '/api/v1/refund-transaction';

    /**
     * HTTP Client.
     */
    protected Client $client;

    /**
     * Shepa constructor.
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
     * Retrieve data from details using its name.
     *
     * @return string
     */
    private function extractDetails(string $name) : mixed
    {
        return empty($this->invoice->getDetails()[$name]) ? null : $this->invoice->getDetails()[$name];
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
        $data = [
            'api' => $this->settings->merchantId,
            'amount' => $this->getInvoiceAmount(),
            'callback' => $this->settings->callbackUrl,
            'mobile' => $this->extractDetails('mobile'),
            'email' => $this->extractDetails('email'),
            'cardnumber' => $this->extractDetails('cardnumber'),
            'description' => $this->extractDetails('description'),
        ];

        $body = $this->fields(
            $this->ask('POST', $this->getPurchaseUrl(), ['form_params' => $data], PurchaseFailedException::class)
        );

        if ($this->hasErrors($body) || empty($body['result']['token'])) {
            throw new PurchaseFailedException($this->errorsOf($body, 'درگاه شناسه‌ای برای پرداخت برنگرداند.'));
        }

        $this->invoice->transactionId($body['result']['token']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->getPaymentUrl() . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment, within 15 minutes: the payer gets the money of an unverified payment back.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $paymentStatus = $this->getRequest()->input('status');

        if ($paymentStatus !== 'success') {
            throw new InvalidPaymentException('تراکنش از سوی کاربر لغو شد.');
        }

        $data = [
            'api' => $this->settings->merchantId,
            'token' => $this->invoice->getTransactionId() ?? $this->getRequest()->input('token'),
            'amount' => $this->getInvoiceAmount()
        ];

        $body = $this->fields(
            $this->ask('POST', $this->getVerificationUrl(), ['json' => $data], InvalidPaymentException::class)
        );
        $result = $body['result'] ?? null;

        if ($this->hasErrors($body) || !is_array($result) || empty($result['refid'])) {
            throw new InvalidPaymentException($this->errorsOf($body, 'پرداخت تایید نشد.'));
        }

        $receipt = $this->createReceipt($result['refid'])
            ->detail([
                'refid' => $result['refid'],
                'transaction_id' => $result['transaction_id'] ?? null,
                'amount' => $result['amount'] ?? null,
                'card_pan' => $result['card_pan'] ?? null,
                'date' => $result['date'] ?? null,
            ])
            ->withFacts(PaymentFacts::read(
                amount: $result['amount'] ?? null,
                referenceNumber: $result['refid'],
                cardNumber: $result['card_pan'] ?? null,
                paidAt: $result['date'] ?? null,
            ));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
    }

    /**
     * Give the whole payment back.
     *
     * The refund has to be turned on in the panel of the gateway, and its account charged. The invoice needs the
     * `transaction_id` detail of the receipt, or the same as `transId`. The page of the gateway does not tell whether
     * it takes a part of the payment, nor what it does with the same request twice: look in the panel before you repeat
     * one without a clear answer.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $this->requireWholeRefund($amount);

        $transactionId = $this->invoice->getDetail('transaction_id') ?? $this->invoice->getDetail('transId');

        if (!is_scalar($transactionId) || (string) $transactionId === '') {
            throw new InvalidRefundException('The "transaction_id" of the receipt is missing.');
        }

        if ($this->getInvoiceAmount() <= 0) {
            throw new InvalidRefundException('The amount of the refund is missing.');
        }

        $body = $this->fields($this->ask('POST', $this->buildUrl(self::REFUND_URL), ['json' => [
            'api' => $this->settings->merchantId,
            'amount' => $this->getInvoiceAmount(),
            'transaction_id' => $transactionId,
        ]], InvalidRefundException::class));

        if ($this->hasErrors($body) || empty($body['success'])) {
            throw new InvalidRefundException($this->errorsOf($body, 'بازگشت وجه انجام نشد.'));
        }

        // the result is the tracking code of the refund
        return $this->createReceipt($this->invoice->getReferenceId() ?? $transactionId)->detail($body);
    }

    public static function supportsPartialRefunds(): bool
    {
        return false;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function hasErrors(array $body): bool
    {
        return !empty($body['error']) || !empty($body['errors']);
    }

    /**
     * The errors of an answer, which have no codes, or the given message for an answer without any.
     *
     * @param array<array-key, mixed> $body
     */
    private function errorsOf(array $body, string $default): string
    {
        $errors = [];
        $given = (array) (empty($body['error']) ? $body['errors'] ?? [] : $body['error']);

        array_walk_recursive($given, static function (mixed $error) use (&$errors): void {
            $errors[] = (string) $error;
        });

        return implode(', ', $errors) ?: $default;
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('shepa', $referenceId);
    }

    /**
     * Retrieve invoice amount
     */
    protected function getInvoiceAmount(): int|float
    {
        return $this->convertAmountToRial($this->invoice->getAmount());
    }

    /**
     * Retrieve purchase url
     */
    protected function getPurchaseUrl(): string
    {
        return $this->buildUrl(self::PURCHASE_URL);
    }

    /**
     * Retrieve Payment url
     */
    protected function getPaymentUrl(): string
    {
        return $this->buildUrl(self::PAYMENT_URL);
    }

    /**
     * Retrieve verification url
     */
    protected function getVerificationUrl(): string
    {
        return $this->buildUrl(self::VERIFICATION_URL);
    }

    /**
     * Combine the active base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        $baseUrl = $this->isSandboxMode()
            ? $this->settings->sandboxBaseUrl
            : $this->settings->normalBaseUrl;

        return rtrim($baseUrl, '/') . $path;
    }

    /**
     * Retrieve payment in sandbox mode?
     */
    protected function isSandboxMode() : bool
    {
        return $this->settings->sandbox;
    }
}
