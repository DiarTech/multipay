<?php

namespace Shetabit\Multipay\Drivers\Zibal;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Zibal, with the services of its documents of 2026-12-12 and 2026-12-14, read on 2026-12-26.
 *
 * @see https://api.zibal.ir/static/helpdocs/ipg.json
 * @see https://api.zibal.ir/static/helpdocs/platform.json
 */
class Zibal extends Driver implements Inquirable, Refundable
{
    use AsksGateway;
    use HasIranCurrency;

    public const string PURCHASE_URL = '/v1/request';
    public const string PAYMENT_URL = '/start/';
    public const string VERIFICATION_URL = '/v1/verify';
    public const string INQUIRY_URL = '/v1/inquiry';
    public const string REFUND_URL = '/v1/account/refund';

    private const int SUCCESS = 100;

    private const int ALREADY_VERIFIED = 201;

    private const int IN_PROCESS = -1;

    private const int REFUND_REGISTERED = 1;

    /**
     * The results of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112, 113, 114, 115, 116, 117, 118, 140, 141,
    ];

    /**
     * The results of a verification that tell the payment is unpaid, failed or does not exist.
     */
    private const array PAYMENT_REFUSALS = [self::NOT_PAID, 203];

    private const int NOT_PAID = 202;

    /**
     * The states of a payment that may still be paid, or that the gateway does not know: waiting, internal error, and
     * the two paid ones, which contradict "not paid".
     */
    private const array OPEN_STATUSES = [-1, -2, 1, 2];

    /**
     * The results of a refund that was not accepted, in the table of the refund and in the general one. Not 5, that the
     * payment was not successful: it may have been reversed before.
     */
    private const array REFUND_REFUSALS = [2, 6, 7, 8, 9, 10, 11, 14, 15, 16, 17, 18, 20, 21, 29, 44];

    /**
     * The results that leave the refund open: "not found" (1) is also "registered", another refund is being done (3) or
     * was done (4), and Zibal checks the problem itself (19, 45 and 500).
     */
    private const array REFUND_UNCLEAR = [1, 3, 4, 19, 45, 500];

    public Client $client;
    /**
     * Zibal constructor.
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
        $mobile = $this->invoice->getDetail('phone')
            ?? $this->invoice->getDetail('cellphone')
            ?? $this->invoice->getDetail('mobile');

        $orderId = $this->invoice->getDetail('orderId')
            ?? $this->invoice->getDetail('order_id')
            ?? $this->invoice->getUuid();

        $data = [
            'callbackUrl' => $this->settings->callbackUrl,
            'merchant' => $this->settings->merchantId,
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'description' => $this->invoice->getDetail('description') ?? $this->settings->description,
            'mobile' => $mobile,
            'orderId' => $orderId
        ];

        /**
         * can pass optionalField in the invoice's details,
         * and it will be merged with the data
         *
         * supported optionalFields:
         * - allowedCards
         * - ledgerId
         * - nationalCode
         * - checkMobileWithCard
         * - percentMode
         * - feeMode
         * - multiplexingInfos
         *
         * @see https://help.zibal.ir/IPG/API/#request
         */
        if (!is_null($optionalField = $this->invoice->getDetail('optionalField')) && is_array($optionalField)) {
            $data = array_merge($data, $optionalField);
        }

        $response = $this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class);
        $body = $this->fields($response);

        if ($response->getStatusCode() !== 200) {
            // connection error
            $message = $body['message'] ?? 'خطا در هنگام درخواست برای پرداخت رخ داده است.';
            throw new PurchaseFailedException($message, (int) $response->getStatusCode());
        }

        $result = $body['result'] ?? null;

        if ($result != self::SUCCESS || empty($body['trackId'])) {
            // gateway errors
            throw $this->failure(
                PurchaseFailedException::class,
                $this->translateStatus($result),
                $result,
                self::PURCHASE_REFUSALS
            );
        }

        $this->invoice->transactionId($body['trackId']);
        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        if (strtolower($this->settings->mode) === 'direct') {
            $payUrl .= '/direct';
        }

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * A payment that was verified before is a PreviouslyVerifiedException: inquiry() tells its reference number,
     * amount and card then.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        if (!is_null($successFlag = $this->getRequest()->input('success')) && !in_array($successFlag, [1, 2])) {
            $status = $this->getRequest()->input('status');

            // the payer brings the callback, so its refusal is not the word of the gateway
            throw new InvalidPaymentException($this->translateStatus($status), (int) $status)
                ->withGatewayCode(is_numeric($status) ? (int) $status : null);
        }

        $trackId = (int) ($this->invoice->getTransactionId() ?? $this->getRequest()->input('trackId'));

        //start verification
        $response = $this->send(self::VERIFICATION_URL, [
            'merchant' => $this->settings->merchantId,
            'trackId' => $trackId,
        ], InvalidPaymentException::class);
        $body = $this->fields($response);

        if ($response->getStatusCode() !== 200) {
            // connection error
            $message = $body['message'] ?? 'خطا در هنگام وریفای تراکنش رخ داده است.';
            throw new InvalidPaymentException($message, (int) $response->getStatusCode());
        }

        $result = $body['result'] ?? null;

        if ($result == self::ALREADY_VERIFIED) {
            // transaction has been verified before
            throw new PreviouslyVerifiedException($this->translateStatus($result), (int) $result)
                ->withGatewayCode((int) $result);
        }

        if ($result != self::SUCCESS) {
            // gateway errors; "not paid" is only final when the state of the payment tells that it is not open any more
            $isOpen = isset($body['status'])
                ? in_array($body['status'], self::OPEN_STATUSES)
                : $result == self::NOT_PAID;

            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($result),
                $result,
                $isOpen ? [] : self::PAYMENT_REFUSALS,
                [self::IN_PROCESS, ...($isOpen ? self::PAYMENT_REFUSALS : [])]
            );
        }

        $receipt = new Receipt('Zibal', $body['refNumber'] ?? $trackId);
        $receipt->detail($body);
        $receipt->withFacts($this->factsOf($body));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
    }

    /**
     * Ask the gateway for the state of the payment, which never replaces verify().
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $response = $this->send(self::INQUIRY_URL, [
            'merchant' => $this->settings->merchantId,
            'trackId' => (int) $this->requireTransactionId(),
        ], InvalidPaymentException::class);
        $body = $this->fields($response);
        $result = $body['result'] ?? null;

        if ($response->getStatusCode() !== 200 || $result != self::SUCCESS) {
            throw new InvalidPaymentException($this->translateStatus($result), (int) $result);
        }

        $status = match ((int) ($body['status'] ?? 0)) {
            -1 => PaymentStatus::PENDING,
            1 => PaymentStatus::SETTLED,
            2 => PaymentStatus::PAID,
            3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 21 => PaymentStatus::FAILED,
            15, 16, 18 => PaymentStatus::REFUNDED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('Zibal', $status)
            ->detail($body)
            ->withFacts($this->factsOf($body));
    }

    /**
     * Give the payment or a part of it back from the bank account that is connected to the panel of Zibal.
     *
     * It takes the `accessToken` of the platform and the `refundAccountId`. With `tryReverse`, Zibal first tries to
     * reverse the whole payment, which costs nothing and is usually possible for an hour.
     *
     * The gateway takes no key that keeps a refund from being done twice. After an unclear answer, look at the refund
     * in the panel before you ask again.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $trackId = $this->requireTransactionId(InvalidRefundException::class);

        foreach (['accessToken', 'refundAccountId'] as $setting) {
            if (empty($this->settings->$setting)) {
                throw new InvalidRefundException("The \"$setting\" setting of Zibal is missing.");
            }
        }

        $data = [
            'trackId' => (int) $trackId,
            'accountId' => (string) $this->settings->refundAccountId,
            'tryReverse' => (bool) ($this->settings->tryReverse ?? false),
        ];

        if ($amount !== null) {
            $data['amount'] = (int) round((float) $this->convertAmountToRial($amount));

            if ($data['amount'] <= 0) {
                throw new InvalidRefundException('The amount to refund must be greater than zero.');
            }
        }

        if (is_string($description = $this->invoice->getDetail('refundDescription'))) {
            $data['description'] = $description;
        }

        $url = rtrim($this->settings->platformBaseUrl ?? 'https://api.zibal.ir', '/') . self::REFUND_URL;
        $response = $this->ask('POST', $url, [
            'json' => $data,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->settings->accessToken,
            ],
        ], InvalidRefundException::class);

        $body = $this->fields($response);
        $result = $body['result'] ?? null;
        $refund = is_array($body['data'] ?? null) ? $body['data'] : [];
        $isReversed = ($refund['reversed'] ?? null) === true;
        $refundId = $refund['split'][0]['refundId'] ?? null;

        // 1 is both "registered" and "the payment is not found", so only the refund itself tells them apart
        if ($result != self::REFUND_REGISTERED || (!$isReversed && !is_scalar($refundId))) {
            throw $this->failure(
                InvalidRefundException::class,
                is_string($body['message'] ?? null) && $body['message'] !== ''
                    ? $body['message']
                    : 'خطا در هنگام استرداد تراکنش رخ داده است.',
                $result,
                self::REFUND_REFUSALS,
                self::REFUND_UNCLEAR
            );
        }

        return new Receipt('Zibal', $isReversed ? $trackId : (string) $refundId)
            ->detail($refund)
            ->withRefundStatus($isReversed ? RefundStatus::DONE : RefundStatus::PENDING);
    }

    /**
     * Zibal gives a part of a payment back too.
     */
    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * The facts of a verification or an inquiry.
     */
    private function factsOf(array $body): PaymentFacts
    {
        return PaymentFacts::read(
            amount: $body['amount'] ?? null,
            referenceNumber: $body['refNumber'] ?? null,
            cardNumber: $body['cardNumber'] ?? null,
            fee: $body['wage'] ?? null,
            paidAt: $body['paidAt'] ?? null,
        );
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
        $referer = $this->settings->referer ?? null;

        return $this->ask('POST', $this->buildUrl($path), [
            RequestOptions::JSON => $data,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                ...($referer === null ? [] : ['Referer' => $referer]),
            ],
        ], $exception);
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    private function translateStatus(mixed $status): string
    {
        $translations = [
            -2 => 'خطای داخلی',
            -1 => 'در انتظار پردخت',
            1 => 'پرداخت شده - تاییدشده',
            2 => 'پرداخت شده - تاییدنشده',
            3 => 'تراکنش توسط کاربر لغو شد.',
            4 => 'شماره کارت نامعتبر می‌باشد.',
            5 => 'موجودی حساب کافی نمی‌باشد.',
            6 => 'رمز واردشده اشتباه می‌باشد.',
            7 => 'تعداد درخواست‌ها بیش از حد مجاز می‌باشد.',
            8 => 'تعداد پرداخت اینترنتی روزانه بیش از حد مجاز می‌باشد.',
            9 => 'مبلغ پرداخت اینترنتی روزانه بیش از حد مجاز می‌باشد.',
            10 => 'صادرکننده‌ی کارت نامعتبر می‌باشد.',
            11 => '‌خطای سوییچ',
            12 => 'کارت قابل دسترسی نمی‌باشد.',
            15 => 'تراکنش استرداد شده',
            16 => 'تراکنش در حال استرداد',
            18 => 'تراکنش ریورس شده',
            21 => 'پذیرنده نامعتبر است.',
            102 => 'merchantیافت نشد.',
            103 => 'merchantغیرفعال',
            104 => 'merchantنامعتبر',
            105 => 'amountبایستی بزرگتر از 1,000 ریال باشد.',
            106 => 'callbackUrlنامعتبر می‌باشد. (شروع با http و یا https)',
            107 => 'percentMode نامعتبر است.',
            108 => 'یک یا چند ذی‌نفع در multiplexingInfos نامعتبر است.',
            109 => 'یک یا چند ذی‌نفع در multiplexingInfos غیرفعال است.',
            110 => 'پرداخت‌کننده‌ی کارمزد در multiplexingInfos مشخص نشده است.',
            111 => 'amount با مجموع سهم‌ها در multiplexingInfos برابر نیست.',
            112 => 'موجودی کیف‌پول کارمزد کافی نیست.',
            113 => 'amountمبلغ تراکنش از سقف میزان تراکنش بیشتر است.',
            114 => 'کدملی ارسالی نامعتبر است.',
            115 => 'IP شما در پنل زیبال ثبت نشده است.',
            116 => 'feeMode نامعتبر است.',
            117 => 'طول callbackUrl بیش از حد مجاز است.',
            118 => 'ساختار multiplexingInfos نامعتبر است.',
            140 => 'callbackUrl ارسال نشده است.',
            141 => 'سهم پرداخت‌کننده‌ی کارمزد از کارمزد کمتر است.',
            201 => 'قبلا تایید شده',
            202 => 'سفارش پرداخت نشده یا ناموفق بوده است.',
            203 => 'trackId نامعتبر می‌باشد.',
        ];

        $unknownError = 'خطای ناشناخته ای رخ داده است.';

        return is_int($status) || is_string($status) ? $translations[$status] ?? $unknownError : $unknownError;
    }
}
