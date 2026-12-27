<?php

namespace Shetabit\Multipay\Drivers\Sizpay;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

/**
 * Sizpay, with the fields of its SOAP document, version 1.011.990811, and the codes of its table of 990327, both read
 * on 2026-12-26.
 *
 * The document calls the services `GetToken` and `Confirm`; this driver has always used `GetToken2` and `Confirm2`,
 * which it does not tell about.
 *
 * @see https://www.sizpay.ir/docs/downloads
 */
class Sizpay extends Driver
{
    use HasIranCurrency;
    use SortsAnswers;

    private const array SUCCESS = ['0', '00'];

    private const string PREVIOUSLY_VERIFIED = '1024';

    /**
     * The codes of an amount the gateway does not take.
     */
    private const array PURCHASE_REFUSALS = [1005, 1006];

    /**
     * The codes of a payment that was canceled, is not known, or went back to the payer before it was verified.
     */
    private const array PAYMENT_REFUSALS = [1018, 1021, 1023, 1026];

    /**
     * The codes of a gateway that is out of order or does not know.
     */
    private const array UNCLEAR_CODES = ['', 1000, 1012, 1013, 1017, 9999];

    public const string PURCHASE_URL = '/KimiaIPGRouteService.asmx?WSDL';
    public const string PAYMENT_URL = '/Route/Payment';
    public const string VERIFICATION_URL = '/KimiaIPGRouteService.asmx?WSDL';

    /**
     * Nextpay Client.
     */
    protected Client $client;

    /**
     * Nextpay constructor.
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
     * @throws \SoapFault
     */
    public function purchase(): string|int|null
    {
        $client = $this->newSoapClient($this->buildUrl(self::PURCHASE_URL));
        // the gateway wants another order id for every request, also for two in the same second
        $orderId = (int) (time().random_int(100000, 999999));
        $invoiceNumber = (string) $this->numericUuid();
        $response = $client->GetToken2([
            'MerchantID' => $this->settings->merchantId,
            'TerminalID' => $this->settings->terminal,
            'UserName' => $this->settings->username,
            'Password' => $this->settings->password,
            'Amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'OrderID' => $orderId,
            'ReturnURL' => $this->settings->callbackUrl,
            'InvoiceNo' => $invoiceNumber,
            'DocDate' => '',
            'ExtraInf' => $invoiceNumber,
            'AppExtraInf' => '',
            'SignData' => $this->settings->SignData
        ])->GetToken2Result;
        $result = $this->read($response);

        if (! $this->isSuccessful($result) || empty($result['Token'])) {
            // error has happened
            throw $this->failure(
                PurchaseFailedException::class,
                $result['Message'] ?? 'خطای ناشناخته رخ داده',
                $result['ResCod'] ?? null,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($result['Token']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL);

        return $this->redirectWithForm(
            $payUrl,
            [
                'MerchantID' => $this->settings->merchantId,
                'TerminalID' => $this->settings->terminal,
                'Token' => $this->invoice->getTransactionId(),
                'SignData' => $this->settings->SignData
            ],
            'POST'
        );
    }

    /**
     * Verify payment, which the gateway accepts within 10 minutes of it: the payer gets the money of an unverified
     * payment back.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function verify() : ReceiptInterface
    {
        $resCode = $this->getRequest()->input('ResCod');
        if (! in_array($resCode, self::SUCCESS)) {
            $message = 'پرداخت توسط کاربر لغو شد';
            throw new InvalidPaymentException($message);
        }

        // the token comes with the browser of the payer, and has to be the one of the invoice
        $token = $this->getRequest()->input('Token');
        $transactionId = (string) $this->invoice->getTransactionId();

        if (! is_scalar($token) || ($transactionId !== '' && (string) $token !== $transactionId)) {
            throw new InvalidPaymentException('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
        }

        $data = [
            'MerchantID'  => $this->settings->merchantId,
            'TerminalID'  => $this->settings->terminal,
            'UserName'    => $this->settings->username,
            'Password'    => $this->settings->password,
            'Token'       => $token,
            'SignData'    => $this->settings->SignData
        ];

        $client = $this->newSoapClient($this->buildUrl(self::VERIFICATION_URL));
        $response = $client->Confirm2($data)->Confirm2Result;
        $result = $this->read($response);
        $code = (string) ($result['ResCod'] ?? '');
        $message = $result['Message'] ?? 'خطا در انجام عملیات رخ داده است';

        if ($code === self::PREVIOUSLY_VERIFIED) {
            throw new PreviouslyVerifiedException($message, (int) $code)->withGatewayCode($code);
        }

        if (! $this->isSuccessful($result) || empty($result['RefNo'])) {
            throw $this->failure(
                InvalidPaymentException::class,
                $message,
                $code,
                self::PAYMENT_REFUSALS,
                // a success without its reference number is no clear one
                [...self::UNCLEAR_CODES, ...self::SUCCESS]
            );
        }

        $receipt = $this->createReceipt($result['RefNo'])
            ->detail(array_diff_key($result, ['Token' => true]))
            ->withFacts(PaymentFacts::read(
                amount: $result['Amount'] ?? null,
                referenceNumber: $result['RefNo'],
                cardNumber: $result['CardNo'] ?? null,
                // the two names the document has for it
                paidAt: $result['TransDate'] ?? $result['TarnsDate'] ?? null,
            ));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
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
     * @param array<array-key, mixed> $result
     */
    private function isSuccessful(array $result): bool
    {
        return in_array((string) ($result['ResCod'] ?? ''), self::SUCCESS, true);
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
     * @param $resCode
     */
    protected function createReceipt(string|int $resCode): Receipt
    {
        return new Receipt('sizpay', $resCode);
    }
}
