<?php

namespace Shetabit\Multipay\Drivers\Saman;

use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;
use SoapClient;
use SoapFault;

/**
 * The old web service of Saman; the newer one is the `sep` driver.
 *
 * Its guides (Esfand 95 and Khordad 1396) were read on 2026-12-26 from copies: the company does not publish them any
 * more.
 *
 * @see https://sepidan.net/sites/default/files/content/gateways/saman-mp-specifications.pdf
 */
class Saman extends Driver implements Reversible
{
    use HasIranCurrency;
    use SortsAnswers;

    /**
     * The code of a payment that does not exist.
     *
     * -6 is about a payment that was reversed and about one that is too old, which may have been verified in time.
     */
    private const array PAYMENT_REFUSALS = [-14];

    /**
     * The codes of a payment that is not given back.
     */
    private const array REVERSAL_REFUSALS = [-1, -14];

    /**
     * The code of an error of the gateway itself, and answers without a code.
     */
    private const array UNCLEAR_CODES = ['', 0, -16];
    public const string PURCHASE_URL = '/Payments/InitPayment.asmx?WSDL';
    public const string PAYMENT_URL = '/payment.aspx';
    public const string VERIFICATION_URL = '/payments/referencepayment.asmx?WSDL';

    /**
     * Saman constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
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
        $data = [
            'MID' => $this->settings->merchantId,
            'ResNum' => $this->invoice->getUuid(),
            'Amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'CellNumber' => ''
        ];

        //set CellNumber for get user cards
        if (!empty($this->invoice->getDetails()['mobile'])) {
            $data['CellNumber'] = $this->invoice->getDetails()['mobile'];
        }

        $soap = $this->soapClient($this->buildUrl(self::PURCHASE_URL));

        $response = $soap->RequestToken($data['MID'], $data['ResNum'], $data['Amount'], $data['CellNumber']);

        $status = (int)$response;

        // if something has done in a wrong way
        if ($status < 0 || !is_scalar($response) || (string) $response === '') {
            $this->purchaseFailed(is_scalar($response) ? (string) $response : null);
        }

        // pay() sends the token to the payment page
        $this->invoice->detail('token', $response);

        // the gateway sends the ResNum back to the callback, where verify() compares it
        $this->invoice->transactionId($data['ResNum']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL);

        return $this->redirectWithForm(
            $payUrl,
            [
                'Token' => $this->invoice->getDetail('token'),
                'RedirectUrl' => $this->settings->callbackUrl,
            ],
            'POST'
        );
    }

    /**
     * Verify payment, which the gateway accepts again for a payment that was verified before: a reference id must not pay
     * for two orders, so refuse one that is in use.
     *
     * It does not give a payment of another amount back, unless the `reverseMismatch` setting is on: the payer brings the
     * reference id, and could have the payment of another order given back, after its delivery.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function verify(): ReceiptInterface
    {
        $resNum = (string) $this->invoice->getTransactionId();

        if ($resNum === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        // a callback of another purchase is refused before the gateway is asked
        if ($resNum !== (string) $this->getRequest()->input('ResNum')) {
            $this->notVerified(-101);
        }

        $data = [
            'RefNum' => $this->requireCallbackField('RefNum'),
            'merchantId' => $this->settings->merchantId,
            'password' => $this->settings->password,
        ];

        $soap = $this->soapClient($this->buildUrl(self::VERIFICATION_URL));
        $status = $this->number($soap->VerifyTransaction($data['RefNum'], $data['merchantId']));

        // nothing or zero is no amount, so it is no payment of another amount either
        if ($status <= 0) {
            $this->notVerified($status);
        }

        $verifiedAmount = $status; // if status is bigger than 0 , it represents amount

        $receipt =  $this->createReceipt($data['RefNum']);
        $receipt->detail([
            'traceNo' => $this->getRequest()->input('TraceNo'),
            'referenceNo' => $this->getRequest()->input('RRN'),
            'transactionId' => $this->getRequest()->input('RefNum'),
            'cardNo' => $this->getRequest()->input('SecurePan'),
        ]);
        $receipt->withFacts(PaymentFacts::read(
            amount: $verifiedAmount,
            referenceNumber: $this->getRequest()->input('RRN'),
            cardNumber: $this->getRequest()->input('SecurePan'),
            cardFromCallback: true,
        ));

        // the gateway leaves comparing the amount to the merchant
        try {
            $this->requireExactAmount($receipt, $this->translateResult(-100), -100);
        } catch (AmountMismatchException $exception) {
            if ($this->settings->reverseMismatch ?? false) {
                try {
                    $soap->reverseTransaction1($data['RefNum'], $data['merchantId'], $data['password'], $verifiedAmount);
                } catch (SoapFault) {
                    // it is still a payment of another amount, and the receipt tells which one to look into
                }
            }

            throw $exception;
        }

        return $receipt;
    }

    /**
     * Take the whole payment back, within 30 minutes of it.
     *
     * The invoice needs the reference id of the receipt.
     *
     * @throws InvalidRefundException
     * @throws SoapFault
     */
    public function reverse(): ReceiptInterface
    {
        $refNum = $this->requireReferenceId(InvalidRefundException::class);
        $merchantId = $this->settings->merchantId;

        $status = $this->number(
            $this->soapClient($this->buildUrl(self::VERIFICATION_URL))->reverseTransaction(
                (string) $refNum,
                $merchantId,
                $this->settings->username ?? $merchantId,
                $this->settings->password
            )
        );

        if ($status !== 1) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateResult($status),
                $status,
                self::REVERSAL_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        return $this->createReceipt($refNum);
    }

    /**
     * The gateway takes a payment back within 30 minutes of it.
     */
    public static function reversalMinutes(): int|null
    {
        return 30;
    }

    /**
     * The whole number the web service answered with, which sends a decimal one; zero when it is no number.
     */
    private function number(mixed $answer): int
    {
        return is_numeric($answer) ? (int) round((float) $answer) : 0;
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * The soap client of the given web service.
     */
    protected function soapClient(string $wsdl): SoapClient
    {
        return $this->newSoapClient(
            $wsdl,
            ['encoding' => 'UTF-8', 'cache_wsdl' => WSDL_CACHE_NONE],
            'DEFAULT:!DH'
        );
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('saman', $referenceId);
    }

    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws PurchaseFailedException
     */
    protected function purchaseFailed(int|string|null $status) : never
    {
        $translations = [
            -1 => ' تراکنش توسط خریدار کنسل شده است.',
            -6 => 'سند قابل برگشت کامل یافته است. یا خارج از زمان 30 دقیقه ارسال شده است.',
            -18 => 'IP Address فروشنده نا‌معتبر است.',
            79 => 'مبلغ سند برگشتی، از مبلغ تراکنش اصلی بیشتر است.',
            12 => 'درخواست برگشت یک تراکنش رسیده است، در حالی که تراکنش اصلی پیدا نمی شود.',
            14 => 'شماره کارت نامعتبر است.',
            15 => 'چنین صادر کننده کارتی وجود ندارد.',
            33 => 'از تاریخ انقضای کارت گذشته است و کارت دیگر معتبر نیست.',
            38 => 'رمز کارت 3 مرتبه اشتباه وارد شده است در نتیجه کارت غیر فعال خواهد شد.',
            55 => 'خریدار رمز کارت را اشتباه وارد کرده است.',
            61 => 'مبلغ بیش از سقف برداشت می باشد.',
            93 => 'تراکنش Authorize شده است (شماره PIN و PAN درست هستند) ولی امکان سند خوردن وجود ندارد.',
            68 => 'تراکنش در شبکه بانکی Timeout خورده است.',
            34 => 'خریدار یا فیلد CVV2 و یا فیلد ExpDate را اشتباه وارد کرده است (یا اصلا وارد نکرده است).',
            51 => 'موجودی حساب خریدار، کافی نیست.',
            84 => 'سیستم بانک صادر کننده کارت خریدار، در وضعیت عملیاتی نیست.',
            96 => 'کلیه خطاهای دیگر بانکی باعث ایجاد چنین خطایی می گردد.',
        ];

        throw $this->failure(
            PurchaseFailedException::class,
            $translations[(string) $status] ?? 'خطای ناشناخته ای رخ داده است.',
            $status,
            [],
            ['']
        );
    }

    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(int $status): never
    {
        throw $this->failure(
            InvalidPaymentException::class,
            $this->translateResult($status),
            $status,
            self::PAYMENT_REFUSALS,
            self::UNCLEAR_CODES
        );
    }

    /**
     * The message of the result of a verification or a reversal.
     */
    private function translateResult(int $status): string
    {
        $translations = [
            -1 => 'خطا در پردازش اطلاعات ارسالی (مشکل در یکی از ورودی ها و ناموفق بودن فراخوانی متد برگشت تراکنش)',
            -3 => 'ورودی ها حاوی کارکترهای غیرمجاز میباشند.',
            -4 => 'کلمه عبور یا کد فروشنده اشتباه است (Merchant Authentication Failed)',
            -6 => 'سند قابل برگشت کامل یافته است. یا خارج از زمان 30 دقیقه ارسال شده است.',
            -7 => 'رسید دیجیتالی تهی است.',
            -8 => 'طول ورودی ها بیشتر از حد مجاز است.',
            -9 => 'وجود کارکترهای غیرمجاز در مبلغ برگشتی.',
            -10 => 'رسید دیجیتالی به صورت Base64 نیست (حاوی کاراکترهای غیرمجاز است)',
            -11 => 'طول ورودی ها کمتر از حد مجاز است.',
            -12 => 'مبلغ برگشتی منفی است.',
            -13 => 'مبلغ برگشتی برای برگشت جزئی بیش از مبلغ برگشت نخورده ی رسید دیجیتالی است.',
            -14 => 'چنین تراکنشی تعریف نشده است.',
            -15 => 'مبلغ برگشتی به صورت اعشاری داده شده است.',
            -16 => 'خطای داخلی سیستم',
            -17 => 'برگشت زدن جزیی تراکنش مجاز نمی باشد.',
            -18 => 'IP Address فروشنده نا معتبر است و یا رمز تابع بازگشتی (reverseTransaction) اشتباه است.',
            -100 => 'مبلغ برگشتی با مبلغ فاکتور همخوانی ندارد.',
            -101 => 'اطلاعات پرداخت با فاکتور همخوانی ندارد.',
        ];

        return $translations[$status] ?? 'خطای ناشناخته ای رخ داده است.';
    }
}
