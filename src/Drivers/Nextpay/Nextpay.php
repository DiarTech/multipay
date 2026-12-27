<?php

namespace Shetabit\Multipay\Drivers\Nextpay;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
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
 * Nextpay, with the services of its web page, which has no version and no date, read on 2026-12-26.
 *
 * @see https://nextpay.org/nx/docs
 */
class Nextpay extends Driver implements Reversible
{
    use AsksGateway;
    use HasIranCurrency;

    private const int REVERSED = -90;

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        -20, -22, -23, -24, -26, -27, -28, -30, -31, -32, -33, -35, -36, -39, -40, -43, -45, -46, -47, -48, -49, -50,
        -51, -52, -60, -61, -62, -63, -64, -65, -66, -67, -68, -69, -70, -71, -73,
    ];

    /**
     * The codes of a payment that the payer or the bank refused. Not -37, that it is not found.
     */
    private const array PAYMENT_REFUSALS = [-2, -4, -34];

    /**
     * The codes of a payment that is not given back. Not -2, -4, -37 and -93, that it is not paid, is canceled or is not
     * found, or that there is not enough money: it may have been reversed before.
     */
    private const array REVERSAL_REFUSALS = [
        -20, -21, -22, -24, -29, -33, -34, -35, -39, -40, -91, -94,
    ];

    /**
     * The codes of a gateway or a bank that is out of order.
     */
    private const array UNCLEAR_CODES = [-41, -42, -44, -72, -92];
    public const string PURCHASE_URL = '/nx/gateway/token';
    public const string PAYMENT_URL = '/nx/gateway/payment/';
    public const string VERIFICATION_URL = '/nx/gateway/verify';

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
        $this->settings = (object)$settings;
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
        $orderId = (string) $this->numericUuid();
        // verify() sends it again, instead of the one the browser of the payer brings
        $this->invoice->detail('purchaseOrderId', $orderId);

        $data = [
            'api_key' => $this->settings->merchantId,
            'order_id' => $orderId,
            'amount' => $this->wholeTomans(),
            'callback_uri' => $this->settings->callbackUrl,
        ];

        if (isset($this->invoice->getDetails()['customer_phone'])) {
            $data['customer_phone'] = $this->invoice->getDetails()['customer_phone'];
        }

        if (isset($this->invoice->getDetails()['custom_json_fields'])) {
            $data['custom_json_fields'] = $this->invoice->getDetails()['custom_json_fields'];
        }

        if (isset($this->invoice->getDetails()['payer_name'])) {
            $data['payer_name'] = $this->invoice->getDetails()['payer_name'];
        }

        if (isset($this->invoice->getDetails()['payer_desc'])) {
            $data['payer_desc'] = $this->invoice->getDetails()['payer_desc'];
        }

        if (isset($this->invoice->getDetails()['auto_verify'])) {
            $data['auto_verify'] = $this->invoice->getDetails()['auto_verify'];
        }

        if (isset($this->invoice->getDetails()['allowed_card'])) {
            $data['allowed_card'] = $this->invoice->getDetails()['allowed_card'];
        }

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::PURCHASE_URL),
            ['form_params' => $data],
            PurchaseFailedException::class
        ));
        $code = $body['code'] ?? '';

        if (!$this->isCode($code, -1) || empty($body['trans_id'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                $this->translateStatusCode($code),
                $code,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($body['trans_id']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $transactionId = $this->invoice->getTransactionId() ?? $this->getRequest()->input('trans_id');

        $data = [
            'api_key' => $this->settings->merchantId,
            'order_id' => $this->invoice->getDetail('purchaseOrderId') ?? $this->getRequest()->input('order_id'),
            'amount' => $this->wholeTomans(),
            'trans_id' => $transactionId,
        ];

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::VERIFICATION_URL),
            ['form_params' => $data],
            InvalidPaymentException::class
        ));
        $code = $body['code'] ?? '';

        if (!$this->isCode($code, 0)) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatusCode($code),
                $code,
                self::PAYMENT_REFUSALS,
                [-1, -3, ...self::UNCLEAR_CODES]
            );
        }

        $this->requireOwnOrder($body, InvalidPaymentException::class);

        $referenceNumber = $body['Shaparak_Ref_Id'] ?? null;

        $receipt = $this->createReceipt(
            is_scalar($referenceNumber) && (string) $referenceNumber !== '' ? $referenceNumber : (string) $transactionId
        )
            ->detail($body)
            ->withFacts(PaymentFacts::read(
                // the gateway tells its amounts in toman
                amount: is_numeric($body['amount'] ?? null) ? $body['amount'] * 10 : null,
                referenceNumber: $referenceNumber,
                cardNumber: $body['card_holder'] ?? null,
            ));

        if ($receipt->getFacts()->amount === null) {
            throw $this->unclear(InvalidPaymentException::class, 'درگاه مبلغ پرداخت را اعلام نکرد.');
        }

        $this->requireInvoiceAmount($receipt, sent: $data['amount'] * 10);

        return $receipt;
    }

    /**
     * Take the whole payment back within 20 minutes of its verification.
     *
     * The invoice needs the transaction id and the amount of the payment.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $transactionId = $this->requireTransactionId(InvalidRefundException::class);

        $body = $this->fields($this->ask('POST', $this->buildUrl(self::VERIFICATION_URL), ['form_params' => [
            'api_key' => $this->settings->merchantId,
            'trans_id' => $transactionId,
            'amount' => $this->wholeTomans(),
            'refund_request' => 'yes_money_back',
        ]], InvalidRefundException::class));
        $code = $body['code'] ?? '';

        if (!$this->isCode($code, self::REVERSED)) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateStatusCode($code),
                $code,
                self::REVERSAL_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->requireOwnOrder($body, InvalidRefundException::class);

        return $this->createReceipt($transactionId)->detail($body);
    }

    /**
     * Refuse an answer about another order than the one of the purchase, when the invoice kept its number.
     *
     * @param class-string<InvalidPaymentException> $exception what the step throws
     *
     * @throws InvalidPaymentException
     */
    private function requireOwnOrder(array $body, string $exception): void
    {
        $orderId = $this->invoice->getDetail('purchaseOrderId');

        if ($orderId === null) {
            return;
        }

        if (!$this->isId($body['order_id'] ?? null)) {
            throw $this->unclear($exception, 'درگاه شماره سفارش پرداخت را اعلام نکرد.');
        }

        if ((string) $body['order_id'] !== (string) $orderId) {
            throw new $exception('پاسخ درگاه درباره‌ی این پرداخت نیست.');
        }
    }

    private function isCode(mixed $code, int $expected): bool
    {
        return !is_bool($code) && is_scalar($code) && (string) $code === (string) $expected;
    }

    /**
     * The amount of the invoice in tomans, of which the gateway takes whole ones.
     */
    private function wholeTomans(): int
    {
        return (int) ceil($this->convertAmountToToman($this->invoice->getAmount()));
    }

    /**
     * The gateway takes a payment back within 20 minutes of its verification.
     */
    public static function reversalMinutes(): int|null
    {
        return 20;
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
        return new Receipt('nextpay', $referenceId);
    }


    /**
     * Convert status to a readable message.
     *
     * @param $code
     */
    private function translateStatusCode(mixed $code): string
    {
        $translations = [
            0 => 'پرداخت تکمیل و با موفقیت انجام شده است',
            -1 => 'منتظر ارسال تراکنش و ادامه پرداخت',
            -2 => 'پرداخت رد شده توسط کاربر یا بانک',
            -3 => 'پرداخت در حال انتظار جواب بانک',
            -4 => 'پرداخت لغو شده است',
            -20 => 'کد api_key ارسال نشده است',
            -21 => 'کد trans_id ارسال نشده است',
            -22 => 'مبلغ ارسال نشده',
            -23 => 'لینک ارسال نشده',
            -24 => 'مبلغ صحیح نیست',
            -25 => 'تراکنش قبلا انجام و قابل ارسال نیست',
            -26 => 'مقدار توکن ارسال نشده است',
            -27 => 'شماره سفارش صحیح نیست',
            -28 => 'مقدار فیلد سفارشی [custom_json_fields] از نوع json نیست',
            -29 => 'کد بازگشت مبلغ صحیح نیست',
            -30 => 'مبلغ کمتر از حداقل پرداختی است',
            -31 => 'صندوق کاربری موجود نیست',
            -32 => 'مسیر بازگشت صحیح نیست',
            -33 => 'کلید مجوز دهی صحیح نیست',
            -34 => 'کد تراکنش صحیح نیست',
            -35 => 'ساختار کلید مجوز دهی صحیح نیست',
            -36 => 'شماره سفارش ارسال نشد است',
            -37 => 'شماره تراکنش یافت نشد',
            -38 => 'توکن ارسالی موجود نیست',
            -39 => 'کلید مجوز دهی موجود نیست',
            -40 => 'کلید مجوزدهی مسدود شده است',
            -41 => 'خطا در دریافت پارامتر، شماره شناسایی صحت اعتبار که از بانک ارسال شده موجود نیست',
            -42 => 'سیستم پرداخت دچار مشکل شده است',
            -43 => 'درگاه پرداختی برای انجام درخواست یافت نشد',
            -44 => 'پاسخ دریاف شده از بانک نامعتبر است',
            -45 => 'سیستم پرداخت غیر فعال است',
            -46 => 'درخواست نامعتبر',
            -47 => 'کلید مجوز دهی یافت نشد [حذف شده]',
            -48 => 'نرخ کمیسیون تعیین نشده است',
            -49 => 'تراکنش مورد نظر تکراریست',
            -50 => 'حساب کاربری برای صندوق مالی یافت نشد',
            -51 => 'شناسه کاربری یافت نشد',
            -52 => 'حساب کاربری تایید نشده است',
            -60 => 'ایمیل صحیح نیست',
            -61 => 'کد ملی صحیح نیست',
            -62 => 'کد پستی صحیح نیست',
            -63 => 'آدرس پستی صحیح نیست و یا بیش از ۱۵۰ کارکتر است',
            -64 => 'توضیحات صحیح نیست و یا بیش از ۱۵۰ کارکتر است',
            -65 => 'نام و نام خانوادگی صحیح نیست و یا بیش از ۳۵ کاکتر است',
            -66 => 'تلفن صحیح نیست',
            -67 => 'نام کاربری صحیح نیست یا بیش از ۳۰ کارکتر است',
            -68 => 'نام محصول صحیح نیست و یا بیش از ۳۰ کارکتر است',
            -69 => 'آدرس ارسالی برای بازگشت موفق صحیح نیست و یا بیش از ۱۰۰ کارکتر است',
            -70 => 'آدرس ارسالی برای بازگشت ناموفق صحیح نیست و یا بیش از ۱۰۰ کارکتر است',
            -71 => 'موبایل صحیح نیست',
            -72 => 'بانک پاسخگو نبوده است لطفا با نکست پی تماس بگیرید',
            -73 => 'مسیر بازگشت دارای خطا میباشد یا بسیار طولانیست',
            -90 => 'بازگشت مبلغ بدرستی انجام شد',
            -91 => 'عملیات ناموفق در بازگشت مبلغ',
            -92 => 'در عملیات بازگشت مبلغ خطا رخ داده است',
            -93 => 'موجودی صندوق کاربری برای بازگشت مبلغ کافی نیست',
            -94 => 'کلید بازگشت مبلغ یافت نشد',
        ];
        $unknownError = 'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

        return is_int($code) || is_string($code) ? $translations[$code] ?? $unknownError : $unknownError;
    }
}
