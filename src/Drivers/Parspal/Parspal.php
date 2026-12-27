<?php

namespace Shetabit\Multipay\Drivers\Parspal;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;
use chillerlan\SimpleCache\CacheOptions;
use chillerlan\SimpleCache\FileCache;
use Psr\SimpleCache\CacheInterface;

/**
 * Parspal, with the states and errors of its help centre, read on 2026-12-26. The reference of its fields could not be
 * read, so the fields are the ones the driver always had.
 *
 * @see https://parspal.com/helpcenter/merchants/error-codes
 */
class Parspal extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The payment was verified before.
     */
    private const string PREVIOUSLY_VERIFIED = 'VERIFIED';

    /**
     * The errors of a purchase the gateway does not take: its amount, or the card or mobile number of the payer.
     */
    private const array PURCHASE_REFUSALS = ['INVALID_AMOUNT', 'INVALID_CARD_NUMBER', 'INVALID_PAYER_MOBILE'];

    private const array PAYMENT_REFUSALS = ['FAILED'];

    /**
     * The errors of a gateway that is out of order.
     */
    private const array UNCLEAR_ERRORS = ['SERVICE_NOT_AVAILABLE', 'UNKNOWN_ERROR'];

    public const string PURCHASE_URL = '/v1/payment/request';
    public const string VERIFICATION_URL = '/v1/payment/verify';

    /**
     * HTTP Client.
     */
    protected Client $client;

    /**
     * Cache
     */
    protected CacheInterface $cache;

    protected const PAYMENT_PURCHASE_STATUS_OK = 'ACCEPTED';

    protected const PAYMENT_VERIFY_STATUS_OK = 'SUCCESSFUL';

    /**
     * Constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
        if (!is_dir((string) $this->settings->cachePath)) {
            mkdir((string) $this->settings->cachePath, 0755, true);
        }

        $this->cache = new FileCache(
            new CacheOptions([
                'cacheFilestorage' => $this->settings->cachePath,
            ])
        );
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
            'amount' => $this->getInvoiceAmount(),
            'return_url' => $this->settings->callbackUrl,
            'order_id' => $this->invoice->getUuid(),
            'description' => $this->extractDetails('description'),
            'payer' => [
                'name' => $this->extractDetails('name'),
                'mobile' => $this->extractDetails('mobile'),
                'email' => $this->extractDetails('email'),
            ],
        ];

        $body = $this->send($this->getPurchaseUrl(), $data, PurchaseFailedException::class);

        if (($body['status'] ?? null) !== self::PAYMENT_PURCHASE_STATUS_OK
            || empty($body['payment_id'])
            || empty($body['link'])
        ) {
            throw $this->failed(PurchaseFailedException::class, $body, self::PURCHASE_REFUSALS);
        }

        $this->invoice->transactionId($body['payment_id']);

        $this->cache->set('payment_link_' . $body['payment_id'], $body['link'], $this->settings->cacheExpireTTL);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->cache->get('payment_link_' . $this->invoice->getTransactionId());

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The `receipt_number` comes with the browser of the payer, and the gateway is only asked about it and the amount:
     * take each one only once.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $paymentStatusCode = $this->getRequest()->input('status');
        $paymentReceiptNumber = $this->getRequest()->input('receipt_number');

        if ($paymentStatusCode != 100) {
            $paymentStatusCode = is_numeric($paymentStatusCode) ? (int) $paymentStatusCode : null;

            throw new InvalidPaymentException($this->translateStatus($paymentStatusCode), (int) $paymentStatusCode);
        }

        if (!is_scalar($paymentReceiptNumber) || (string) $paymentReceiptNumber === '') {
            throw new InvalidPaymentException('The receipt number of the payment is missing.');
        }

        $data = [
            'amount' => $this->getInvoiceAmount(),
            'receipt_number' => $paymentReceiptNumber,
        ];

        $body = $this->send($this->getVerificationUrl(), $data, InvalidPaymentException::class);
        $status = $body['status'] ?? null;

        if ($status === self::PREVIOUSLY_VERIFIED) {
            throw new PreviouslyVerifiedException($this->messageOf($body))->withGatewayCode($status);
        }

        if ($status !== self::PAYMENT_VERIFY_STATUS_OK) {
            throw $this->failed(InvalidPaymentException::class, $body, self::PAYMENT_REFUSALS);
        }

        $receipt =  $this->createReceipt($paymentReceiptNumber);

        $receipt->detail([
            'id' => $body['id'] ?? null,
            'paid_amount' => $body['paid_amount'] ?? null,
            'message' => $body['message'] ?? null,
        ]);
        $paid = $body['paid_amount'] ?? null;

        $paid = is_string($paid) ? str_replace(',', '', trim($paid)) : $paid;

        if ($paid !== null && $paid !== '' && !$this->isPaid($paid, $data['amount'])) {
            throw new AmountMismatchException($receipt);
        }

        return $receipt;
    }

    /**
     * Whether the paid amount covers the one of the invoice.
     *
     * The gateway compares the amount as well. A higher one may hold a fee the payer paid, which no document tells: the
     * `acceptHigherAmount` setting refuses it when it is off.
     */
    private function isPaid(mixed $paid, int|float $amount): bool
    {
        if (!is_numeric($paid)) {
            return false;
        }

        $difference = (float) $paid - $amount;

        return $difference > -1 && ($difference < 1 || ($this->settings->acceptHigherAmount ?? true));
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     *
     * @return array<array-key, mixed>
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $url, array $data, string $exception): array
    {
        return $this->fields($this->ask('POST', $url, [
            'headers' => ['ApiKey' => $this->settings->merchantId],
            'json' => $data,
        ], $exception));
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param array<array-key, mixed>                                       $body
     * @param list<string>                                                  $refusals
     */
    private function failed(
        string $exception,
        array $body,
        array $refusals
    ): PurchaseFailedException|InvalidPaymentException {
        $error = $body['error_code'] ?? null;

        return $this->failure(
            $exception,
            $this->messageOf($body),
            is_scalar($error) && (string) $error !== '' ? (string) $error : (string) ($body['status'] ?? ''),
            $refusals,
            self::UNCLEAR_ERRORS
        );
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function messageOf(array $body): string
    {
        $message = $body['message'] ?? null;

        return is_string($message) && $message !== '' ? $message : $this->translateStatus(null);
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('parspal', $referenceId);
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

    /**
     * Convert status to a readable message.
     *
     * @param $status
     */
    private function translateStatus(int|string|null $status): string
    {
        $translations = [
            '99' => 'انصراف کاربر از پرداخت',
            '88' => 'پرداخت ناموفق',
            '77' => 'لغو پرداخت توسط کاربر',
        ];

        $unknownError = 'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

        return $translations[(string) $status] ?? $unknownError;
    }
}
