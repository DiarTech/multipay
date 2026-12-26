<?php

namespace Shetabit\Multipay\Drivers\Novinopay;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Novinopay, with the services of its page (no version or date), read on 2026-12-26.
 *
 * @see https://novinopay.com/docs
 */
class Novinopay extends Driver
{
    use AsksGateway;
    use HasIranCurrency;
    public const string PURCHASE_URL = '/payment/ipg/v2/request';
    public const string VERIFICATION_URL = '/payment/ipg/v2/verification';

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-1, -101, -102, -103, -104, -105, -106, -107, -117];

    /**
     * The codes of a payment that failed, that was given back, or that is given back since it is too late to verify it.
     */
    private const array PAYMENT_REFUSALS = [-112, -113, -114, -115, -116];

    /**
     * The code of an error of the gateway itself.
     */
    private const array UNCLEAR_CODES = [-108];

    protected Client $client;

    /**
     * The payment page of the transaction, handed out by the gateway on purchase.
     */
    protected string|null $paymentUrl = null;

    /**
     * Novinopay constructor.
     * Construct the class with the relevant settings.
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
     * @see https://novinopay.com/docs
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $data = [
            'merchant_id' => $this->settings->merchantId,
            'amount' => (int) $this->convertAmountToRial($this->invoice->getAmount()),
            'callback_url' => $this->settings->callbackUrl,
            'invoice_id' => (string) ($this->invoice->getDetail('orderId') ?? $this->invoice->getUuid()),
            'description' => $this->invoice->getDetail('description') ?? $this->settings->description,
        ];

        $optional = [
            'mobile' => $this->invoice->getDetail('mobile')
                ?? $this->invoice->getDetail('phone')
                ?? $this->invoice->getDetail('cellphone'),
            'email' => $this->invoice->getDetail('email'),
            'name' => $this->invoice->getDetail('name'),
            'card_pan' => $this->invoice->getDetail('cardPan'),
        ];

        $data += array_filter($optional, fn ($value): bool => $value !== null);

        $body = $this->send($this->buildUrl(self::PURCHASE_URL), $data, PurchaseFailedException::class);

        if ($this->status($body) !== '100') {
            throw $this->failure(
                PurchaseFailedException::class,
                $this->errorMessage($body),
                $this->status($body),
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        if (!isset($body['data']['authority'], $body['data']['payment_url'])) {
            throw new PurchaseFailedException('درگاه بدون شناسه تراکنش و آدرس پرداخت پاسخ داد.');
        }

        $this->invoice->transactionId($body['data']['authority']);
        $this->paymentUrl = $body['data']['payment_url'];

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
            throw new InvalidPaymentException('The transaction has no payment page yet, purchase it first.');
        }

        return $this->redirectWithForm($this->paymentUrl, [], 'GET');
    }

    /**
     * Verify payment, which the gateway accepts within 10 minutes of the return of the payer.
     *
     * @see https://novinopay.com/docs
     *
     * @throws InvalidPaymentException
     * @throws PreviouslyVerifiedException
     */
    public function verify(): ReceiptInterface
    {
        $paymentStatus = $this->getRequest()->input('PaymentStatus');

        if ($paymentStatus !== null && $paymentStatus !== 'OK') {
            throw new InvalidPaymentException('پرداخت ناموفق بوده و یا توسط کاربر لغو شده است.');
        }

        $body = $this->send($this->buildUrl(self::VERIFICATION_URL), [
            'merchant_id' => $this->settings->merchantId,
            'amount' => (int) $this->convertAmountToRial($this->invoice->getAmount()),
            'authority' => (string) ($this->invoice->getTransactionId() ?? $this->getRequest()->input('Authority')),
        ], InvalidPaymentException::class);

        $status = $this->status($body);

        if ($status === '101' && !isset($body['data']['ref_id'])) {
            throw new PreviouslyVerifiedException($this->errorMessage($body), 101);
        }

        if ($status !== '100' && $status !== '101') {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->errorMessage($body),
                $status,
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        if (!isset($body['data']['ref_id'])) {
            throw new UnclearPaymentException('درگاه بدون شماره پیگیری تراکنش پاسخ داد.');
        }

        $receipt = $this->receiptOf($body['data']);
        $this->requireInvoiceAmount($receipt);

        if ($status === '101') {
            throw new PreviouslyVerifiedException($this->errorMessage($body), 101)->withReceipt($receipt);
        }

        return $receipt;
    }

    /**
     * The receipt of a verified payment.
     */
    private function receiptOf(array $payment): Receipt
    {
        return new Receipt('novinopay', $payment['ref_id'])->detail($payment)->withFacts(PaymentFacts::read(
            amount: $payment['amount'] ?? null,
            referenceNumber: $payment['ref_id'],
            cardNumber: $payment['card_pan'] ?? null,
            paidAt: $payment['payment_time'] ?? null,
        ));
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * Send a request to the gateway and hand back its decoded answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     */
    protected function send(string $url, array $data, string $exception): array
    {
        return $this->fields($this->ask('POST', $url, [
            RequestOptions::JSON => $data,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
            ],
        ], $exception));
    }

    /**
     * The status of an answer of the gateway, which the gateway sends as a string.
     */
    protected function status(array $body): string|null
    {
        return isset($body['status']) ? (string) $body['status'] : null;
    }

    /**
     * The reason the gateway gave for the status of its answer.
     */
    protected function errorMessage(array $body): string
    {
        $status = $this->status($body);
        $translations = [
            101 => 'عملیات پرداخت موفق بوده و قبلا تاییدیه تراکنش انجام شده است.',
            -1 => 'درخواست بر اساس اعتبارسنجی اولیه رد شد.',
            -101 => 'کد پذیرنده وارد شده نامعتبر یا غیرفعال است.',
            -102 => 'آی‌پی سرور درخواست دهنده معتبر نمی‌باشد.',
            -103 => 'آدرس بازگشتی با آدرس درگاه پرداخت ثبت شده همخوانی ندارد.',
            -104 => 'مبلغ ارسال شده صحیح نمی‌باشد.',
            -105 => 'مجموع مبلغ تراکنش و کارمزد نباید بیش از 4,000,000,000 ریال باشد.',
            -106 => 'شماره کارت ارسالی معتبر نمی‌باشد.',
            -107 => 'وب‌سرویس مقصد جهت اتصال معتبر نمی‌باشد.',
            -108 => 'ایجاد تراکنش با خطای سیستمی مواجه شد.',
            -109 => 'مقدار authority معتبر نبوده و یا با کد پذیرنده مطابقت ندارد.',
            -110 => 'مبلغ ارسال شده برای تاییدیه با مبلغ تراکنش یکسان نیست.',
            -111 => 'تراکنش در انتظار پرداخت می‌باشد.',
            -112 => 'تراکنش ناموفق بوده و امکان تایید آن وجود ندارد.',
            -113 => 'مدت زمان تایید تراکنش به اتمام رسیده و مبلغ به حساب پرداخت کننده برگشت خواهد خورد.',
            -114 => 'تراکنش به حساب پرداخت کننده مرجوع شده است.',
            -115 => 'سشن ایجاد شده جهت پرداخت منقضی شده است.',
            -116 => 'وریفای تراکنش از سمت بانک رد شد.',
            -117 => 'ارسال شماره کارت جهت پرداخت الزامی می‌باشد.',
        ];

        if ($status !== null && isset($translations[(int) $status])) {
            return $translations[(int) $status];
        }

        return is_string($body['message'] ?? null) && $body['message'] !== ''
            ? $body['message']
            : 'خطای ناشناخته‌ای رخ داده است.';
    }
}
