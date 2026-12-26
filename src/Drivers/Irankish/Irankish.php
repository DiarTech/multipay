<?php

namespace Shetabit\Multipay\Drivers\Irankish;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Irankish, with the services of its technical guide, version 11 (1405/02/26), read on 2026-12-26.
 *
 * @see https://www.irankish.com/App_Data_Public/IPG/IPG_TechnicalGuide.V11.pdf
 */
class Irankish extends Driver implements Inquirable, Reversible
{
    use AsksGateway;
    use HasIranCurrency;

    public const string PURCHASE_URL = '/api/v3/tokenization/make';
    public const string PAYMENT_URL = '/iuiv3/IPG/Index/';
    public const string VERIFICATION_URL = '/api/v3/confirmation/purchase';
    public const string REVERSE_URL = '/api/v3/confirmation/reversePurchase';
    public const string INQUIRY_URL = '/api/v3/inquiry/single';

    private const string SUCCESS = '00';

    private const int ALREADY_REVERSED = 2;

    /**
     * The codes that tell the bank did not pay, or paid the money back: pages 35 to 41 of the guide.
     */
    private const array NOT_PAID_CODES = [2, 5, 14, 17, self::NOT_FOUND, 31, 42, 51, 54, 55, 56, 61, 62, 65, 75, 78, 79, 80, 98];

    private const int NOT_FOUND = 25;

    /**
     * The codes that tell the request itself is not accepted.
     */
    private const array REJECTED_CODES = [
        3, 12, 13, 30, 40, 57, 58, 63, 64, 97, 901, 902, 903, 904, 905, 906, 907, 909, 910, 911, 912, 913, 914, 915,
        916, 917, 918, 919, 920, 921, 922, 923, 928, 929, 930, 936, 937,
    ];

    /**
     * The codes of a gateway or a bank that is out of order: they do not tell what became of the request.
     */
    private const array UNCLEAR_CODES = [34, 84, 86, 90, 91, 93, 96, 200];

    /**
     * HTTP client of the driver, with the older ciphers of the gateway.
     */
    protected Client $client;

    /**
     * Irankish constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient(['curl' => [CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1']]);
    }

    private function generateAuthenticationEnvelope(string $pubKey, string $terminalID, string $password, int|float $amount): array
    {
        $data = $terminalID . $password . str_pad((string) $amount, 12, '0', STR_PAD_LEFT) . '00';
        $data = hex2bin($data);
        $AESSecretKey = openssl_random_pseudo_bytes(16);
        $ivlen = openssl_cipher_iv_length($cipher = 'AES-128-CBC');
        $iv = openssl_random_pseudo_bytes($ivlen);
        $ciphertext_raw = openssl_encrypt($data, $cipher, $AESSecretKey, $options = OPENSSL_RAW_DATA, $iv);
        $hmac = hash('sha256', $ciphertext_raw, true);
        $crypttext = '';

        openssl_public_encrypt($AESSecretKey . $hmac, $crypttext, $pubKey);

        return [
            'data' => bin2hex($crypttext),
            'iv' => bin2hex($iv),
        ];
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

        $response = $this->call(self::PURCHASE_URL, [
            'request' => [
                'acceptorId' => $this->settings->acceptorId,
                'amount' => $amount,
                'billInfo' => null,
                'paymentId' => null,
                'requestId' => uniqid(),
                'requestTimestamp' => time(),
                'revertUri' => $this->settings->callbackUrl,
                'terminalId' => $this->settings->terminalId,
                'transactionType' => 'Purchase',
            ],
            'authenticationEnvelope' => $this->generateAuthenticationEnvelope(
                $this->settings->pubKey,
                $this->settings->terminalId,
                $this->settings->password,
                $amount
            ),
        ], PurchaseFailedException::class);

        if (!$this->isSuccessful($response) || empty($response['result']['token'])) {
            $code = $this->code($response);
            $message = is_string($response['description'] ?? null) && $response['description'] !== ''
                ? $response['description']
                : 'خطا در هنگام درخواست برای پرداخت رخ داده است.';

            throw $this->failure(
                PurchaseFailedException::class,
                $message,
                $code,
                [...self::REJECTED_CODES, ...self::NOT_PAID_CODES],
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($response['result']['token']);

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
                'tokenIdentity' => $this->invoice->getTransactionId()
            ],
            'POST'
        );
    }

    /**
     * Verify payment, which the gateway accepts within 20 minutes of it; after that it gives the money back by itself.
     *
     * The details of the receipt hold the `systemTraceAuditNumber`, which reverse() needs.
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $request = $this->getRequest();
        $status = $request->input('responseCode');

        // the payer brings the callback, so its refusal is not the word of the gateway
        if ($status != self::SUCCESS) {
            throw new InvalidPaymentException($this->translateStatus($status), (int) $status);
        }

        $referenceNumber = $request->input('retrievalReferenceNumber');

        if (!is_scalar($referenceNumber) || (string) $referenceNumber === '') {
            throw new InvalidPaymentException($this->translateStatus(null));
        }

        $token = $request->input('token');
        $transactionId = (string) $this->invoice->getTransactionId();

        // the callback has to be about the token of the purchase
        if ($transactionId !== '' && (!is_scalar($token) || (string) $token !== $transactionId)) {
            throw new InvalidPaymentException('نشانه بازگشتی از درگاه با نشانه پرداخت مطابقت ندارد.');
        }

        $traceNumber = $request->input('systemTraceAuditNumber');

        $response = $this->call(self::VERIFICATION_URL, [
            'terminalId' => $this->settings->terminalId,
            'retrievalReferenceNumber' => $referenceNumber,
            'systemTraceAuditNumber' => $traceNumber,
            'tokenIdentity' => $token,
        ], InvalidPaymentException::class);

        if (!$this->isSuccessful($response)) {
            $this->notVerified($response);
        }

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        // the result of the bank itself, which has its own code
        if (isset($result['responseCode']) && $result['responseCode'] !== self::SUCCESS) {
            $this->notVerified($result);
        }

        $receipt = $this->createReceipt($referenceNumber);
        $receipt->detail($result);
        $receipt->detail([
            'systemTraceAuditNumber' => $traceNumber,
            'maskedPan' => $request->input('maskedPan'),
            'sha256OfPan' => $request->input('sha256OfPan'),
        ]);
        $receipt->withFacts(PaymentFacts::read(
            amount: $result['amount'] ?? null,
            referenceNumber: $referenceNumber,
            cardNumber: $request->input('maskedPan'),
            cardHash: $request->input('sha256OfPan'),
            cardFromCallback: true,
        ));

        $this->requireInvoiceAmount($receipt);

        return $receipt;
    }

    /**
     * Ask the gateway for the state of the payment by its token, which it answers for 7 days.
     *
     * The service is in version 9 of the technical guide (pages 23 to 25) and not in version 11 any more, so ask
     * Irankish whether it is open for the terminal.
     *
     * @see https://www.irankish.com/App_Data_Public/IPG/IPG_TechnicalGuide.V9.pdf
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $response = $this->call(self::INQUIRY_URL, [
            'passPhrase' => $this->settings->password,
            'terminalId' => $this->settings->terminalId,
            'findOption' => 2,
            'tokenIdentity' => $this->requireTransactionId(InvalidPaymentException::class),
        ], InvalidPaymentException::class);

        $result = $response['result'] ?? null;

        if (!$this->isSuccessful($response) || !is_array($result) || $result === []) {
            $code = $this->code($response);

            throw new InvalidPaymentException($this->translateStatus($code), $code);
        }

        $transaction = $this->paidTransaction($result);

        $status = match (true) {
            !isset($transaction['responseCode']) => PaymentStatus::UNKNOWN,
            ($transaction['isReversed'] ?? false) === true => PaymentStatus::REFUNDED,
            ($transaction['isVerified'] ?? false) === true => PaymentStatus::SETTLED,
            $transaction['responseCode'] === self::SUCCESS => PaymentStatus::PAID,
            in_array($this->code($transaction), self::UNCLEAR_CODES, true) => PaymentStatus::UNKNOWN,
            default => PaymentStatus::FAILED,
        };

        return new Inquiry('irankish', $status)
            ->detail($transaction)
            ->withFacts(PaymentFacts::read(
                amount: $transaction['amount'] ?? null,
                referenceNumber: $transaction['retrievalReferenceNumber'] ?? null,
                cardNumber: $transaction['maskedPan'] ?? null,
                cardHash: $transaction['sha256OfPan'] ?? null,
            ));
    }

    /**
     * Take the whole payment back, on the day of the payment and before 23:45 less the time the gateway set for the
     * merchant. The merchant has to ask Irankish for this service with an official letter first (pages 33 and 34).
     *
     * The invoice needs the reference id of the receipt, and its `systemTraceAuditNumber` as a detail.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $referenceNumber = $this->requireReferenceId(InvalidRefundException::class);
        $traceNumber = $this->invoice->getDetail('systemTraceAuditNumber');

        if (!is_scalar($traceNumber) || (string) $traceNumber === '') {
            throw new InvalidRefundException('The "systemTraceAuditNumber" of the receipt is missing.');
        }

        $response = $this->call(self::REVERSE_URL, [
            'terminalId' => $this->settings->terminalId,
            'retrievalReferenceNumber' => (string) $referenceNumber,
            'systemTraceAuditNumber' => (string) $traceNumber,
            'tokenIdentity' => $this->requireTransactionId(InvalidRefundException::class),
        ], InvalidRefundException::class);

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];
        $answer = $this->isSuccessful($response) && isset($result['responseCode']) ? $result : $response;
        $code = $this->code($answer);

        // a payment that was reversed before is what was asked for
        $isReversed = $this->isSuccessful($response) && ($answer['responseCode'] ?? null) === self::SUCCESS;

        if (!$isReversed && $code !== self::ALREADY_REVERSED) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateStatus($code),
                $code,
                [...self::REJECTED_CODES, ...self::NOT_PAID_CODES],
                self::UNCLEAR_CODES
            );
        }

        $receipt = $this->createReceipt($referenceNumber);
        $receipt->detail($result);

        return $receipt;
    }

    /**
     * The gateway takes a payment back until the end of its day, so there is no number of minutes to tell.
     */
    public static function reversalMinutes(): int|null
    {
        return null;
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
        return new Receipt('irankish', $referenceId);
    }

    /**
     * Send the given data to the gateway, and retrieve its answer; an answer that is no object is an empty one.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function call(string $url, array $data, string $exception): array
    {
        return $this->fields($this->ask('POST', $this->buildUrl($url), ['json' => $data], $exception));
    }

    /**
     * Whether the gateway did what it was asked.
     */
    private function isSuccessful(array $response): bool
    {
        return ($response['responseCode'] ?? null) === self::SUCCESS && ($response['status'] ?? true) !== false;
    }

    /**
     * The code of an answer, which the gateway sends as text with leading zeros.
     */
    private function code(array $response): int
    {
        $code = $response['responseCode'] ?? null;

        return is_numeric($code) ? (int) $code : 0;
    }

    /**
     * The transaction of an inquiry: of the attempts with one token, the one that was paid.
     */
    private function paidTransaction(array $result): array
    {
        if (!array_is_list($result)) {
            return $result;
        }

        $transactions = array_filter($result, is_array(...));

        foreach ($transactions as $transaction) {
            if (($transaction['responseCode'] ?? null) === self::SUCCESS) {
                return $transaction;
            }
        }

        return array_values($transactions)[0] ?? [];
    }

    /**
     * Fail the verification with the answer of the gateway.
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(array $answer): never
    {
        $code = $this->code($answer);
        $message = $this->translateStatus($answer['responseCode'] ?? null);

        throw $this->failure(
            InvalidPaymentException::class,
            $message,
            $code,
            // the browser of the payer brings the reference of a payment that is not found
            array_values(array_diff(self::NOT_PAID_CODES, [self::NOT_FOUND])),
            self::UNCLEAR_CODES
        );
    }

    /**
     * The message of the given code of the gateway.
     */
    private function translateStatus(mixed $status): string
    {
        $translations = [
            5 => 'از انجام تراکنش صرف نظر شد',
            17 => 'از انجام تراکنش صرف نظر شد',
            3 => 'پذیرنده فروشگاهی نامعتبر است',
            64 => 'مبلغ تراکنش نادرست است، جمع مبالغ تقسیم وجوه برابر مبلغ کل تراکنش نمی باشد',
            94 => 'تراکنش تکراری است',
            25 => 'تراکنش اصلی یافت نشد',
            77 => 'روز مالی تراکنش نا معتبر است',
            63 => 'کد اعتبار سنجی پیام نا معتبر است',
            97 => 'کد تولید کد اعتبار سنجی نا معتبر است',
            30 => 'فرمت پیام نادرست است',
            86 => 'شتاب در حال  Off Sign است',
            55 => 'رمز کارت نادرست است',
            40 => 'عمل درخواستی پشتیبانی نمی شود',
            57 => 'انجام تراکنش مورد درخواست توسط پایانه انجام دهنده مجاز نمی باشد',
            58 => 'انجام تراکنش مورد درخواست توسط پایانه انجام دهنده مجاز نمی باشد',
//            63 => 'تمهیدات امنیتی نقض گردیده است',
            96 => 'قوانین سامانه نقض گردیده است ، خطای داخلی سامانه',
            2 => 'تراکنش قبال برگشت شده است',
            54 => 'تاریخ انقضا کارت سررسید شده است',
            62 => 'کارت محدود شده است',
            75 => 'تعداد دفعات ورود رمز اشتباه از حد مجاز فراتر رفته است',
            14 => 'اطالعات کارت صحیح نمی باشد',
            51 => 'موجودی حساب کافی نمی باشد',
            56 => 'اطالعات کارت یافت نشد',
            61 => 'مبلغ تراکنش بیش از حد مجاز است',
            65 => 'تعداد دفعات انجام تراکنش بیش از حد مجاز است',
            78 => 'کارت فعال نیست',
            79 => 'حساب متصل به کارت بسته یا دارای اشکال است',
            42 => 'کارت یا حساب مبدا در وضعیت پذیرش نمی باشد',
//            42 => 'کارت یا حساب مقصد در وضعیت پذیرش نمی باشد',
            31 => 'عدم تطابق کد ملی خریدار با دارنده کارت',
            98 => 'سقف استفاده از رمز دوم ایستا به پایان رسیده است',
            901 => 'درخواست نا معتبر است )Tokenization(',
            902 => 'پارامترهای اضافی درخواست نامعتبر می باشد )Tokenization(',
            903 => 'شناسه پرداخت نامعتبر می باشد )Tokenization(',
            904 => 'اطالعات مرتبط با قبض نا معتبر می باشد )Tokenization(',
            905 => 'شناسه درخواست نامعتبر می باشد )Tokenization(',
            906 => 'درخواست تاریخ گذشته است )Tokenization(',
            907 => 'آدرس بازگشت نتیجه پرداخت نامعتبر می باشد )Tokenization(',
            909 => 'پذیرنده نامعتبر می باشد)Tokenization(',
            910 => 'پارامترهای مورد انتظار پرداخت تسهیمی تامین نگردیده است)Tokenization(',
            911 => 'پارامترهای مورد انتظار پرداخت تسهیمی نا معتبر یا دارای اشکال می باشد)Tokenization(',
            912 => 'تراکنش درخواستی برای پذیرنده فعال نیست )Tokenization(',
            913 => 'تراکنش تسهیم برای پذیرنده فعال نیست )Tokenization(',
            914 => 'آدرس آی پی دریافتی درخواست نا معتبر می باشد',
            915 => 'شماره پایانه نامعتبر می باشد )Tokenization(',
            916 => 'شماره پذیرنده نا معتبر می باشد )Tokenization(',
            917 => 'نوع تراکنش اعالم شده در خواست نا معتبر می باشد )Tokenization(',
            918 => 'پذیرنده فعال نیست)Tokenization(',
            919 => 'مبالغ تسهیمی ارائه شده با توجه به قوانین حاکم بر وضعیت تسهیم پذیرنده ، نا معتبر است )Tokenization(',
            920 => 'شناسه نشانه نامعتبر می باشد',
            921 => 'شناسه نشانه نامعتبر و یا منقضی شده است',
            922 => 'نقض امنیت درخواست )Tokenization(',
            923 => 'ارسال شناسه پرداخت در تراکنش قبض مجاز نیست)Tokenization(',
            928 => 'مبلغ مبادله شده نا معتبر می باشد)Tokenization(',
            929 => 'شناسه پرداخت ارائه شده با توجه به الگوریتم متناظر نا معتبر می باشد)Tokenization(',
            930 => 'کد ملی ارائه شده نا معتبر می باشد)Tokenization(',
            12 => 'تراکنش نامعتبر است',
            13 => 'مبلغ تراکنش نادرست است',
            34 => 'تراکنش مالی تایید نشد، در صورت برداشت وجه مبلغ تا 72 ساعت کاری برگشت داده می شود',
            80 => 'حساب دارنده کارت دارای اشکال است',
            84 => 'سامانه مرکزی دچار اشکال است',
            90 => 'سامانه در حال پایان روز مالی است',
            91 => 'پاسخی از صادر کننده کارت دریافت نشد',
            92 => 'کارت عضو شتاب نیست',
            93 => 'سرویس دهنده مشغول است و تراکنش تکمیل نشد',
            200 => 'تراکنش انجام نشد، بعدا پیگیری کنید',
            936 => 'دامنه آدرس بازگشت با دامنه پذیرنده یکی نیست',
            937 => 'کد ملی رمز شده نا معتبر است',
        ];

        $status = is_numeric($status) ? (int) $status : null;

        return $translations[$status ?? ''] ?? 'خطای ناشناخته ای رخ داده است.';
    }
}
