<?php

namespace Shetabit\Multipay\Drivers\Poolam;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Poolam, now Polam, with the services of its page (changed on 2026-11-29), read on 2026-12-26.
 *
 * The page has them at `https://polam.io`: set it as `normalBaseUrl` when the default does not answer.
 *
 * @see https://polam.io/documents/ipg-mpg/
 */
class Poolam extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The codes of an amount the gateway does not take.
     */
    private const array PURCHASE_REFUSALS = [102, 113];

    /**
     * The codes of a payment that was not made, was canceled, or is not known.
     */
    private const array PAYMENT_REFUSALS = [200, 201, 202];

    /**
     * The codes of a gateway, or of its bank, that is out of order.
     */
    private const array UNCLEAR_CODES = [114, 301];

    public const string PURCHASE_URL = '/invoice/request/';
    public const string PAYMENT_URL = '/invoice/pay/';
    public const string VERIFICATION_URL = '/invoice/check/';

    /**
     * Poolam Client.
     */
    protected Client $client;

    /**
     * Poolam constructor.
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
        $amount = $this->convertAmountToRial($this->invoice->getAmount());

        $data = [
            'api_key' => $this->settings->merchantId,
            'amount' => $amount,
            'return_url' => $this->settings->callbackUrl,
        ];

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::PURCHASE_URL),
            ['form_params' => $data],
            PurchaseFailedException::class
        ));

        if (!$this->isSuccessful($body) || empty($body['invoice_key'])) {
            // some error has happened
            throw $this->failed(PurchaseFailedException::class, $body, self::PURCHASE_REFUSALS);
        }

        $this->invoice->transactionId($body['invoice_key']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The gateway verifies a payment only once, and has no code for a payment that was verified before: do not take the
     * failure of a second verification as a payment that was not made.
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $data = [
            'api_key' => $this->settings->merchantId,
        ];

        $transactionId = $this->invoice->getTransactionId() ?? $this->getRequest()->input('invoice_key');

        if (!is_scalar($transactionId) || (string) $transactionId === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::VERIFICATION_URL) . rawurlencode((string) $transactionId),
            ['form_params' => $data],
            InvalidPaymentException::class
        ));

        if (!$this->isSuccessful($body)) {
            throw $this->failed(InvalidPaymentException::class, $body, self::PAYMENT_REFUSALS);
        }

        // the page of the gateway does not tell about the code of the bank any more
        $receipt = $this->createReceipt($body['bank_code'] ?? $transactionId)
            ->detail($body)
            ->withFacts(PaymentFacts::read(
                amount: $body['amount'] ?? null,
                referenceNumber: $body['bank_code'] ?? null,
            ));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function isSuccessful(array $body): bool
    {
        return (string) ($body['status'] ?? '') === '1';
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param array<array-key, mixed>                                       $body
     * @param list<int>                                                     $refusals
     */
    private function failed(
        string $exception,
        array $body,
        array $refusals
    ): PurchaseFailedException|InvalidPaymentException {
        return $this->failure(
            $exception,
            empty($body['errorDescription']) ? 'خطای ناشناخته ای رخ داده است.' : $body['errorDescription'],
            $body['errorCode'] ?? null,
            $refusals,
            self::UNCLEAR_CODES,
        );
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('poolam', $referenceId);
    }
}
