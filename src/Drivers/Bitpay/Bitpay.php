<?php

namespace Shetabit\Multipay\Drivers\Bitpay;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Bitpay, with the services of its guide BP_PGW_DOC, version 2.2 (1404/07/21), read on 2026-12-26.
 *
 * @see https://bitpay.ir/codes/PDF/gateway-help-v2.2.pdf
 */
class Bitpay extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The answers to a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-1, -2, -3, -4];

    /**
     * The answer to a purchase when the gateway has no connection.
     */
    private const int NO_CONNECTION = -5;

    /**
     * The status of a payment that is not known, or was not successful.
     */
    private const int NOT_PAID = -4;

    private const int ALREADY_VERIFIED = 11;

    public const string PURCHASE_URL = '/payment/gateway-send';
    public const string PAYMENT_URL = '/payment/gateway-{id_get}-get';
    public const string VERIFICATION_URL = '/payment/gateway-result-second';

    /**
     * HTTP Client.
     */
    protected Client $client;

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
     *
     * @throws \Shetabit\Multipay\Exceptions\PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $res = $this->post(self::PURCHASE_URL, [
            'api' => $this->settings->api_token,
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'redirect' => $this->settings->callbackUrl,
            'factorId' => $this->extractDetails('factorId'),
            'name' => $this->extractDetails('name'),
            'email' => $this->extractDetails('email'),
            'description' => $this->extractDetails('description'),
        ], PurchaseFailedException::class);

        if (is_numeric($res) && $res > 0) {
            $this->invoice->transactionId($res);

            return $this->invoice->getTransactionId();
        }

        throw $this->failure(
            PurchaseFailedException::class,
            $this->purchaseTranslateStatus($res),
            $res,
            self::PURCHASE_REFUSALS,
            [self::NO_CONNECTION]
        );
    }

    public function pay(): RedirectionForm
    {
        $url = str_replace('{id_get}', $this->invoice->getTransactionId(), $this->buildUrl(self::PAYMENT_URL));

        return $this->redirectWithForm($url, [], 'GET');
    }

    /**
     * @throws \Shetabit\Multipay\Exceptions\InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $id_get = $this->getRequest()->get('id_get');
        $transactionId = (string) $this->invoice->getTransactionId();

        // the callback has to be about the payment of the invoice
        if ($transactionId !== '' && (!is_scalar($id_get) || (string) $id_get !== $transactionId)) {
            throw new InvalidPaymentException('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
        }

        $trans_id = $this->requireCallbackField('trans_id');

        $result = json_decode($this->post(self::VERIFICATION_URL, [
            'api' => $this->settings->api_token,
            'id_get' => $id_get,
            'trans_id' => $trans_id,
            'json' => 1,
        ], InvalidPaymentException::class));
        $statusCode = $result->status ?? null;
        $statusCode = is_numeric($statusCode) ? (int) $statusCode : null;

        if ($statusCode !== 1 && $statusCode !== self::ALREADY_VERIFIED) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->paymentTranslateStatus($statusCode),
                $statusCode,
                [self::NOT_PAID]
            );
        }

        $receipt = $this->createReceipt($trans_id)->withFacts(PaymentFacts::read(
            amount: $result->amount ?? null,
            cardNumber: $result->cardNum ?? null,
        ));

        $receipt->detail([
            'amount' => ($result->amount ?? 0) / $this->settings->currency->ratio(),
            'cardNum' => $result->cardNum ?? null,
            'factorId' => $result->factorId ?? null,
        ]);

        $this->requireInvoiceAmount($receipt);

        if ($statusCode === self::ALREADY_VERIFIED) {
            throw (new PreviouslyVerifiedException($this->paymentTranslateStatus($statusCode), $statusCode))
                ->withReceipt($receipt);
        }

        return $receipt;
    }

    /**
     * Send the fields to the gateway, and retrieve the body of its answer.
     *
     * @param array<string, mixed>                                          $fields
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function post(string $path, array $fields, string $exception): string
    {
        return trim((string) $this->ask('POST', $this->buildUrl($path), [
            'form_params' => array_map(strval(...), $fields),
        ], $exception)->getBody());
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
        return new Receipt('bitpay', $referenceId);
    }

    /**
     * Convert purchase status to a readable message.
     *
     * @param $status
     */
    private function purchaseTranslateStatus(string $status): string
    {
        $translations = [
            '-1' => 'Api ارسالی با نوع Api تعریف شده در bitpay سازگار نیست',
            '-2' => 'مقدار amount داده عددی نمی‌باشد و یا کمتر از ۵۰۰۰ ریال است',
            '-3' => 'مقدار redirect رشته null است',
            '-4' => 'درگاهی با اطلاعات ارسالی شما وجود ندارد و یا در حالت انتظار می‌باشد',
            '-5' => 'خطا در اتصال به درگاه، لطفا مجدد تلاش کنید',
        ];

        $unknownError = 'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

        return array_key_exists($status, $translations) ? $translations[$status] : $unknownError;
    }

    /**
     * Convert payment status to a readable message.
     *
     * @param $status
     */
    private function paymentTranslateStatus(int|string|null $status): string
    {
        $translations = [
            '-1' => 'Api ارسالی با نوع Api تعریف شده در bitpay سازگار نیست',
            '-2' => 'tran_id ارسال شده، داده عددی نمی‌باشد',
            '-3' => 'id_get ارسال شده، داده عددی نمی‌باشد',
            '-4' => 'چنین تراکنشی در پایگاه داده وجود ندارد و یا موفقیت آمیز نبوده است',
            '11' => 'تراکنش از قبل وریفای شده است',
        ];

        $unknownError = 'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

        return $translations[(string) $status] ?? $unknownError;
    }
}
