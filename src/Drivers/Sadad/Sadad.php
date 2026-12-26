<?php

namespace Shetabit\Multipay\Drivers\Sadad;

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
use DateTimeZone;
use DateTime;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Sadad, with the services of its guide, version 1.11 (1401/06/07), read on 2026-12-26.
 *
 * @see https://sadadpsp.ir/dargah-pardakht
 */
class Sadad extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    private const int ALREADY_VERIFIED = 100;

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        3, 23, 58, 61, 1000, 1001, 1003, 1004, 1005, 1011, 1012, 1017, 1018, 1019, 1020, 1023, 1024, 1025, 1026, 1027,
        1028, 1029, 1030, 1031, 1032, 1033, 1036, 1037, 1040, 1053, 1055, 1072, 1101, 1103, 1104, 1105,
    ];

    /**
     * The codes of a payment that was given back.
     *
     * The code of a payment that is too old, 101, is not one of them: it may have been verified in time. Neither is -1,
     * which is about wrong parameters too.
     */
    private const array PAYMENT_REFUSALS = [1105];

    /**
     * The codes of a gateway that is out of order.
     */
    private const array UNCLEAR_CODES = [1002, 1006, 1015, 1056, 1058, 1061, 1064, 1065, 1066, 1068];
    public const string PAYMENT_BY_MULTI_IDENTITY_URL = '/VPG/api/v0/PaymentByMultiIdentityRequest';
    public const string PAYMENT_BY_IDENTITY_URL = '/api/v0/PaymentByIdentity/PaymentRequest';
    public const string PAYMENT_URL = '/api/v0/Request/PaymentRequest';
    public const string PURCHASE_URL = '/Purchase';
    public const string VERIFICATION_URL = '/VPG/api/v0/Advice/Verify';

    /**
     * Sadad Client.
     */
    protected Client $client;

    /**
     * Sadad constructor.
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
        $terminalId = $this->settings->terminalId;
        $orderId = $this->numericUuid();
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $key = $this->settings->key;

        $signData = $this->encrypt_pkcs7("$terminalId;$orderId;$amount", $key);
        $iranTime = new DateTime('now', new DateTimeZone('Asia/Tehran'));

        //set Description for payment
        if (!empty($this->invoice->getDetails()['description'])) {
            $description = $this->invoice->getDetails()['description'];
        } else {
            $description = $this->settings->description;
        }

        //set MobileNo for get user cards
        $mobile = empty($this->invoice->getDetails()['mobile']) ? '' : $this->invoice->getDetails()['mobile'];

        $data = [
            'MerchantId' => $this->settings->merchantId,
            'ReturnUrl' => $this->settings->callbackUrl,
            'LocalDateTime' => $iranTime->format('m/d/Y g:i:s a'),
            'SignData' => $signData,
            'TerminalId' => $terminalId,
            'Amount' => $amount,
            'OrderId' => $orderId,
            'additionalData' => $description,
            'UserId' => $mobile,
        ];

        $mode = $this->getMode();

        if ($mode === 'paymentbyidentity') {
            //set PaymentIdentity for payment
            if (!empty($this->invoice->getDetails()['payment_identity'])) {
                $data['PaymentIdentity'] = $this->invoice->getDetails()['payment_identity'];
            } else {
                $data['PaymentIdentity'] = $this->settings->PaymentIdentity;
            }
        } elseif ($mode === 'paymentbymultiidentity') {
            //set MultiIdentityData for payment
            if (!empty($this->invoice->getDetails()['multi_identity_rows'])) {
                $multiIdentityRows = $this->invoice->getDetails()['multi_identity_rows'];
            } else {
                $multiIdentityRows = $this->settings->MultiIdentityRows;
            }

           
            $multiIdentityRows = array_map(function (array $item): array {
                $item['Amount'] = $this->convertAmountToRial($item['Amount']);
                return $item;
            }, $multiIdentityRows);

            $data['MultiIdentityData'] = ['MultiIdentityRows' => $multiIdentityRows];
        }

        $body = $this->send($this->getPaymentUrl(), $data, PurchaseFailedException::class);
        if ($body === []) {
            throw new PurchaseFailedException('دسترسی به صفحه مورد نظر امکان پذیر نمی باشد.');
        }

        $resCode = $this->resCode($body);

        if ($resCode !== '0' || empty($body['Token'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                is_string($body['Description'] ?? null) ? $body['Description'] : $this->translateStatus($resCode),
                $resCode,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($body['Token']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $token = $this->invoice->getTransactionId();
        $payUrl = $this->getPurchaseUrl();

        return $this->redirectWithForm($payUrl, ['Token' => $token], 'GET');
    }

    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $key = $this->settings->key;
        $token = $this->invoice->getTransactionId() ?? $this->getRequest()->input('token');
        $resCode = $this->getRequest()->input('ResCode');

        if ($resCode != 0) {
            $resCode = is_scalar($resCode) ? (string) $resCode : '';

            throw new InvalidPaymentException($this->translateStatus($resCode), (int) $resCode);
        }

        $data = [
            'Token' => $token,
            'SignData' => $this->encrypt_pkcs7($token, $key)
        ];

        $url = $this->buildUrl($this->settings->verificationPath ?? self::VERIFICATION_URL);
        $body = $this->send($url, $data, InvalidPaymentException::class);
        $bodyResponse = $this->resCode($body);
        $isRepeated = $bodyResponse === (string) self::ALREADY_VERIFIED;

        if ($bodyResponse !== '0' && !$isRepeated) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($bodyResponse),
                $bodyResponse,
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        /**
         * شماره سفارش : $orderId = $this->getRequest()->input('OrderId')
         * شماره پیگیری : $body['SystemTraceNo']
         * شماره مرجع : $body['RetrivalRefNo']
         */

        $receipt = $this->createReceipt($body['SystemTraceNo'] ?? '');
        $receipt->detail([
            'orderId' => $body['OrderId'] ?? null,
            'traceNo' => $body['SystemTraceNo'] ?? null,
            'referenceNo' => $body['RetrivalRefNo'] ?? null,
            'description' => $body['Description'] ?? null,
        ]);
        $receipt->withFacts(PaymentFacts::read(
            amount: $body['Amount'] ?? null,
            referenceNumber: $body['RetrivalRefNo'] ?? null,
            cardNumber: $this->getRequest()->input('PrimaryAccNo'),
            cardHash: $this->getRequest()->input('HashedCardNo'),
            paidAt: $body['TransactionDate'] ?? null,
            cardFromCallback: true,
        ));

        $this->requireInvoiceAmount($receipt);

        if ($isRepeated) {
            throw new PreviouslyVerifiedException($this->translateStatus($bodyResponse), self::ALREADY_VERIFIED)
                ->withReceipt($receipt);
        }

        return $receipt;
    }

    /**
     * Send the given data to the gateway, and retrieve the fields of its answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $url, array $data, string $exception): array
    {
        return $this->fields($this->ask('POST', $url, [
            'json' => $data,
            'headers' => [
                'Content-Type' => 'application/json',
                'User-Agent' => '',
            ],
        ], $exception));
    }

    /**
     * The code of an answer, or null when it has none.
     */
    private function resCode(array $body): string|null
    {
        $code = $body['ResCode'] ?? null;

        return is_int($code) || is_string($code) ? (string) $code : null;
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('sadad', $referenceId);
    }

    /**
     * Create sign data(Tripledes(ECB,PKCS7))
     *
     * @param $str
     * @param $key
     */
    protected function encrypt_pkcs7(string $str, string $key): string
    {
        $key = base64_decode($key);
        $ciphertext = OpenSSL_encrypt($str, 'DES-EDE3', $key, OPENSSL_RAW_DATA);

        return base64_encode($ciphertext);
    }

    /**
     * Retrieve payment mode.
     */
    protected function getMode() : string
    {
        return strtolower($this->settings->mode);
    }


    /**
     * Retrieve purchase url
     */
    protected function getPurchaseUrl() : string
    {
        return $this->buildUrl(self::PURCHASE_URL);
    }

    /**
     * Retrieve Payment url
     */
    protected function getPaymentUrl() : string
    {
        $path = match ($this->getMode()) {
            'paymentbyidentity' => self::PAYMENT_BY_IDENTITY_URL,
            'paymentbymultiidentity' => self::PAYMENT_BY_MULTI_IDENTITY_URL,
            default => self::PAYMENT_URL,
        };

        return $this->buildUrl($path);
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * Convert status to a readable message.
     *
     * @param $status
     */
    private function translateStatus(int|string|null $status): string
    {
        $translations = [
            '0' => 'تراکنش با موفقیت انجام شد',
            '3' => 'پذيرنده کارت فعال نیست لطفا با بخش امور پذيرندگان، تماس حاصل فرمائید',
            '23' => 'پذيرنده کارت نا معتبر لطفا با بخش امور پذيرندگان، تماس حاصل فرمائید',
            '58' => 'انجام تراکنش مربوطه توسط پايانه ی انجام دهنده مجاز نمی باشد',
            '61' => 'مبلغ تراکنش از حد مجاز بالاتر است',
            '100' => 'این تراکنش قبلا تایید شده است',
            '101' => 'مهلت ارسال تراکنش به پايان رسیده است',
            '1000' => 'ترتیب پارامترهای ارسالی اشتباه می باشد',
            '1001' => 'پارامترهای پرداخت اشتباه می باشد',
            '1002' => 'خطا در سیستم- تراکنش ناموفق',
            '1003' => 'IP پذيرنده اشتباه است',
            '1004' => 'شماره پذيرنده اشتباه است',
            '1005' => 'خطای دسترسی:لطفا بعدا تلاش فرمايید',
            '1006' => 'خطا در سیستم',
            '1011' => 'درخواست تکراری- شماره سفارش تکراری می باشد',
            '1012' => 'اطلاعات پذيرنده صحیح نیست، يکی از موارد تاريخ،زمان يا کلید تراکنش اشتباه است',
            '1015' => 'پاسخ خطای نامشخص از سمت مرکز',
            '1017' => 'مبلغ درخواستی شما جهت پرداخت از حد مجاز تعريف شده برای اين پذيرنده بیشتر است',
            '1018' => 'اشکال در تاريخ و زمان سیستم. لطفا تاريخ و زمان سرور خود را با بانک هماهنگ نمايید',
            '1019' => 'امکان پرداخت از طريق سیستم شتاب برای اين پذيرنده امکان پذير نیست',
            '1020' => 'پذيرنده غیرفعال شده است',
            '1023' => 'آدرس بازگشت پذيرنده نامعتبر است',
            '1024' => 'مهر زمانی پذيرنده نامعتبر است',
            '1025' => 'امضا تراکنش نامعتبر است',
            '1026' => 'شماره سفارش تراکنش نامعتبر است',
            '1027' => 'شماره پذيرنده نامعتبر است',
            '1028' => 'شماره ترمینال پذيرنده نامعتبر است',
            '1029' => 'آدرس IP پرداخت در محدوده آدرس های معتبر اعلام شده توسط پذيرنده نیست',
            '1030' => 'آدرس Domain پرداخت در محدوده آدرس های معتبر اعلام شده توسط پذیرنده نیست',
            '1031' => 'مهلت زمانی شما جهت پرداخت به پايان رسیده است.لطفا مجددا سعی بفرمایید',
            '1032' => 'پرداخت با اين کارت , برای پذيرنده مورد نظر شما امکان پذير نیست',
            '1033' => 'به علت مشکل در سايت پذيرنده, پرداخت برای اين پذيرنده غیرفعال شده است',
            '1036' => 'اطلاعات اضافی ارسال نشده يا دارای اشکال است',
            '1037' => 'شماره پذيرنده يا شماره ترمینال پذيرنده صحیح نمیباشد',
            '1053' => 'خطا: درخواست معتبر، از سمت پذيرنده صورت نگرفته است لطفا اطلاعات پذيرنده خود را چک کنید',
            '1055' => 'مقدار غیرمجاز در ورود اطلاعات',
            '1056' => 'سیستم موقتا قطع میباشد.لطفا بعدا تلاش فرمايید',
            '1058' => 'سرويس پرداخت اينترنتی خارج از سرويس می باشد.لطفا بعدا سعی بفرمایید',
            '1061' => 'اشکال در تولید کد يکتا. لطفا مرورگر خود را بسته و با اجرای مجدد عملیات پرداخت را انجام دهید',
            '1064' => 'لطفا مجددا سعی بفرمايید',
            '1065' => 'ارتباط ناموفق .لطفا چند لحظه ديگر مجددا سعی کنید',
            '1066' => 'سیستم سرويس دهی پرداخت موقتا غیر فعال شده است',
            '1068' => 'با عرض پوزش به علت بروزرسانی , سیستم موقتا قطع میباشد',
            '1072' => 'خطا در پردازش پارامترهای اختیاری پذيرنده',
            '1101' => 'مبلغ تراکنش نامعتبر است',
            '1103' => 'توکن ارسالی نامعتبر است',
            '1104' => 'اطلاعات تسهیم صحیح نیست',
            '1105' => 'تراکنش بازگشت داده شده است(مهلت زمانی به پايان رسیده است)'
        ];

        $unknownError = 'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

        return $translations[(string) $status] ?? $unknownError;
    }
}
