<?php

namespace Shetabit\Multipay\Drivers\Yekpay;

use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\SortsAnswers;
use stdClass;

/**
 * Yekpay, with the services of its page (last changed on 2024-09-26), read on 2026-12-26.
 *
 * The page has them at `https://gate.ypsapi.com`: set it as `normalBaseUrl` when the default does not answer.
 *
 * @see https://docs.yekpay.com/
 */
class Yekpay extends Driver
{
    use SortsAnswers;

    private const int SUCCESS = 100;

    /**
     * The code of an order the gateway does not take: its currencies, or its amount.
     */
    private const array PURCHASE_REFUSALS = [-4, -5];

    private const array UNCLEAR_CODES = ['', -100];
    public const string PURCHASE_URL = '/api/payment/server?wsdl';
    public const string PAYMENT_URL = '/api/payment/start/';
    public const string VERIFICATION_URL = '/api/payment/server?wsdl';

    /**
     * Yekpay constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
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
     * @throws \SoapFault
     */
    public function purchase(): string|int|null
    {
        $client = $this->newSoapClient($this->buildUrl(self::PURCHASE_URL), ['trace' => true]);

        $data = new stdClass();

        if (!empty($this->invoice->getDetails()['description'])) {
            $description = $this->invoice->getDetails()['description'];
        } else {
            $description = $this->settings->description;
        }

        $data->merchantId = $this->settings->merchantId;
        $data->amount = $this->invoice->getAmount();
        $data->callback = $this->settings->callbackUrl;
        $data->orderNumber = (string) $this->numericUuid();

        $data->fromCurrencyCode = (int) $this->settings->fromCurrencyCode;
        $data->toCurrencyCode = (int) $this->settings->toCurrencyCode;

        $data->firstName = $this->extractDetails('firstName');
        $data->lastName = $this->extractDetails('lastName');
        $data->email = $this->extractDetails('email');
        $data->mobile = $this->extractDetails('mobile');

        $data->address = $this->extractDetails('address');
        $data->country = $this->extractDetails('country');
        $data->postalCode = $this->extractDetails('postalCode');
        $data->city = $this->extractDetails('city');

        $data->description = $description;

        $response = $this->read($client->request($data));

        if ((int) ($response['Code'] ?? 0) !== self::SUCCESS || empty($response['Authority'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                $response['Description'] ?? 'payment failed',
                $response['Code'] ?? null,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($response['Authority']);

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
     * The page does not tell in which of the two currencies the amount of the answer is. It is compared when both are the
     * same one, or with the `checkAmount` setting. Without that, set the transaction id of the purchase on the invoice, or
     * compare the `OrderNo` and the `Amount` of the receipt: the authority of the callback may be of another payment.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function verify() : ReceiptInterface
    {
        $options = ['trace' => true];
        $client = $this->newSoapClient($this->buildUrl(self::VERIFICATION_URL), $options);

        $data = new stdClass();

        $data->merchantId = $this->settings->merchantId;
        $data->authority = $this->invoice->getTransactionId() ?? $this->requireCallbackField('authority');

        $response = $this->read($client->verify($data));

        if ((int) ($response['Code'] ?? 0) !== self::SUCCESS || empty($response['Reference'])) {
            throw $this->failure(
                InvalidPaymentException::class,
                $response['Description'] ?? $response['message'] ?? 'payment failed',
                $response['Code'] ?? null,
                [],
                self::UNCLEAR_CODES
            );
        }

        $receipt = $this->createReceipt($response['Reference'])->detail($response);
        $this->requireAmountOf($receipt, $response['Amount'] ?? null);

        return $receipt;
    }

    /**
     * Refuse a verified payment of another amount than the one of the invoice.
     *
     * @throws AmountMismatchException
     */
    private function requireAmountOf(Receipt $receipt, mixed $paid): void
    {
        $isSameCurrency = (int) $this->settings->fromCurrencyCode === (int) $this->settings->toCurrencyCode;
        $expected = (float) $this->invoice->getAmount();

        if ($paid === null || $expected <= 0 || !($this->settings->checkAmount ?? $isSameCurrency)) {
            return;
        }

        $paid = is_scalar($paid) ? str_replace(',', '', (string) $paid) : '';

        if (!is_numeric($paid) || round((float) $paid, 2) !== round($expected, 2)) {
            throw new AmountMismatchException($receipt);
        }
    }

    /**
     * The fields of an answer, which is a JSON text inside the SOAP one.
     *
     * @return array<array-key, mixed>
     */
    private function read(mixed $answer): array
    {
        $fields = is_string($answer) ? json_decode($answer, true) : null;

        return is_array($fields) ? $fields : [];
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
    protected function createReceipt(string|int $referenceId) : Receipt
    {
        return new Receipt('yekpay', $referenceId);
    }
}
