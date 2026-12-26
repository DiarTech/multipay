<?php

namespace Shetabit\Multipay\Drivers\SEP;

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
 * Saman Electronic Payment, with the services of its guide, version 3.6 (Dey 1404), read on 2026-12-26.
 *
 * @see https://sep.ir/uploads/1/2026/May/11/IPG_Doc.zip
 */
class SEP extends Driver implements Reversible
{
    use AsksGateway;
    use HasIranCurrency;

    private const int REVERSED = 5;

    /**
     * The codes of a token request that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [5, 8, 12, 21];

    /**
     * The code of a payment that was given back.
     *
     * The ones of a payment that is not found or is too old are not here: the browser of the payer brings the reference,
     * and the payment may have been verified in time.
     */
    private const array PAYMENT_REFUSALS = [self::REVERSED];

    /**
     * The code of a payment that is not given back, since it does not exist. Not that it is too old: it may have been
     * reversed before.
     */
    private const array REVERSAL_REFUSALS = [-2];

    /**
     * The code of a second request for the same payment, which tells nothing about the first one.
     */
    private const array UNCLEAR_CODES = [2];
    public const string TOKEN_URL = '/onlinepg/onlinepg';
    public const string PAYMENT_URL = '/OnlinePG/OnlinePG';
    public const string VERIFICATION_URL = '/verifyTxnRandomSessionkey/ipg/VerifyTransaction';
    public const string REVERSE_URL = '/verifyTxnRandomSessionkey/ipg/ReverseTransaction';

    /**
     * SEP HTTP Client.
     */
    protected Client $client;

    /**
     * The payment page the token response names in its X-IPG-Url header, if any.
     *
     * SEP sends it for terminals on its neo-pg gateway, which expect the token there instead of at apiPaymentUrl.
     */
    protected string|null $paymentUrl = null;

    /**
     * SEP constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->client = $this->newHttpClient([
            'curl' => [CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1'],
        ]);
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
        $data = [
            'action' => 'token',
            'TerminalId' => $this->settings->terminalId,
            'Amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'ResNum' => $this->invoice->getUuid(),
            'RedirectUrl' => $this->settings->callbackUrl,
            'CellNumber' => $this->invoice->getDetail('mobile') ?? '',
            'ResNum1' => $this->invoice->getDetail('ResNum1') ?? '',
            'ResNum2' => $this->invoice->getDetail('ResNum2') ?? '',
            'ResNum3' => $this->invoice->getDetail('ResNum3') ?? '',
            'ResNum4' => $this->invoice->getDetail('ResNum4') ?? '',
        ];

        $response = $this->ask(
            'POST',
            $this->buildUrl(self::TOKEN_URL),
            ['json' => $data],
            PurchaseFailedException::class
        );
        $responseData = $this->fields($response);

        if (($responseData['status'] ?? null) != 1 || empty($responseData['token'])) {
            $errorCode = $responseData['errorCode'] ?? null;

            $this->purchaseFailed(is_scalar($errorCode) ? (string) $errorCode : null);
        }

        // set transaction id
        $this->invoice->transactionId($responseData['token']);
        $this->paymentUrl = $this->httpsUrl($response->getHeaderLine('X-IPG-Url'));

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->paymentUrl ?? $this->buildUrl(self::PAYMENT_URL);

        return $this->redirectWithForm(
            $payUrl,
            [
                'Token' => $this->invoice->getTransactionId(),
                'GetMethod' => false,
            ]
        );
    }

    /**
     * Verify payment, which the gateway accepts again for a payment that was verified before, without telling its order: a
     * reference id must not pay for two orders of the same amount, so refuse one that is in use.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $status = (int)$this->getRequest()->input('Status');
        if ($status !== 2) {
            throw new InvalidPaymentException($this->translateStatus($status), $status);
        }

        if ($this->invoice->getTransactionId() !== $this->getRequest()->input('Token')) {
            $this->notVerified(-108);
        }

        $data = [
            'RefNum' => $this->requireCallbackField('RefNum'),
            'TerminalNumber' => $this->settings->terminalId,
        ];

        $responseData = $this->operate(self::VERIFICATION_URL, $data, InvalidPaymentException::class);
        $resultCode = $responseData['ResultCode'];

        if ($resultCode != 0) {
            $this->notVerified($resultCode);
        }

        $transactionDetail = is_array($responseData['TransactionDetail'] ?? null)
            ? $responseData['TransactionDetail']
            : [];

        $receipt = $this->createReceipt($data['RefNum']);
        $receipt->detail([
            'traceNo' => $transactionDetail['StraceNo'] ?? null,
            'referenceNo' => $transactionDetail['RRN'] ?? null,
            'transactionId' => $this->getRequest()->input('ResNum'),
            'RefNum' => $transactionDetail['RefNum'] ?? null,
            'cardNo' => $transactionDetail['MaskedPan'] ?? null,
        ]);

        // Add additional data specific for SEP gateway
        $receipt->detail([
            'TerminalNumber' => $transactionDetail['TerminalNumber'] ?? null,
            'OrginalAmount' => $transactionDetail['OrginalAmount'] ?? null,
            'AffectiveAmount' => $transactionDetail['AffectiveAmount'] ?? null,
            'StraceDate' => $transactionDetail['StraceDate'] ?? null,
            // SEP documents are not up-to-date. This will fix different
            // between variable name in docs and actual returned values.
            'Amount' => $transactionDetail['OrginalAmount'] ?? null,
        ]);
        $receipt->withFacts(PaymentFacts::read(
            amount: $transactionDetail['AffectiveAmount'] ?? null,
            referenceNumber: $transactionDetail['RRN'] ?? null,
            cardNumber: $transactionDetail['MaskedPan'] ?? null,
            cardHash: $transactionDetail['HashedPan'] ?? null,
            paidAt: $transactionDetail['StraceDate'] ?? null,
        ));

        // the gateway leaves comparing the amount to the merchant
        $this->requireExactAmount($receipt, $this->translateResult(-107), -107);

        return $receipt;
    }

    /**
     * Take the whole verified payment back, within 50 minutes of it.
     *
     * The gateway has a code for a repeated request too, without telling what became of the first one: it is no clear
     * answer.
     *
     * The invoice needs the reference id of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $refNum = $this->requireReferenceId(InvalidRefundException::class);
        $answer = $this->operate(self::REVERSE_URL, [
            'RefNum' => (string) $refNum,
            'TerminalNumber' => $this->settings->terminalId,
        ], InvalidRefundException::class);
        $code = $answer['ResultCode'];

        // a payment that was reversed before is what was asked for
        if ($code != 0 && $code != self::REVERSED) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateResult($code),
                $code,
                self::REVERSAL_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        return $this->createReceipt($refNum)
            ->detail(is_array($answer['TransactionDetail'] ?? null) ? $answer['TransactionDetail'] : []);
    }

    /**
     * The gateway takes a verified payment back within 50 minutes of it.
     */
    public static function reversalMinutes(): int|null
    {
        return 50;
    }

    /**
     * Ask the gateway for an operation on a payment, and retrieve its answer, which has a result code.
     *
     * @param class-string<InvalidPaymentException> $exception thrown without a result code
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidPaymentException
     */
    private function operate(string $path, array $data, string $exception): array
    {
        $answer = $this->fields($this->ask('POST', $this->buildUrl($path), ['json' => $data], $exception));
        $code = $answer['ResultCode'] ?? null;

        if (!is_int($code) && !is_string($code)) {
            throw $this->failure($exception, $this->translateResult(null), null, [], ['']);
        }

        return $answer;
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * The given url if it is a valid https url, null otherwise.
     */
    private function httpsUrl(string $url): string|null
    {
        $isHttps = strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';

        return $isHttps && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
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
        throw $this->failure(
            PurchaseFailedException::class,
            $this->translateStatus($status),
            $status,
            self::PURCHASE_REFUSALS
        );
    }

    /**
     * The message of the error code of the token request, or of the status of the callback.
     */
    protected function translateStatus(int|string|null $status) : string
    {
        $translations = [
            1 => ' تراکنش توسط خریدار لغو شده است.',
            2 => 'پرداخت با موفقیت انجام شد.',
            3 => 'پرداخت انجام نشد.',
            4 => 'کاربر در بازه زمانی تعیین شده پاسخی ارسال نکرده است.',
            5 => 'پارامترهای ارسالی نامعتبر است.',
            8 => 'آدرس سرور پذیرنده نامعتبر است.',
            9 => 'رمز کارت 3 مرتبه اشتباه وارد شده است در نتیجه کارت غیر فعال خواهد شد.',
            10 => 'توکن ارسال شده یافت نشد.',
            11 => 'با این شماره ترمینال فقط تراکنش های توکنی قابل پرداخت هستند.',
            12 => 'شماره ترمینال ارسال شده یافت نشد.',
            21 => 'محدودیت های مدل چند حسابی رعایت نشده است.',
        ];

        return $translations[(int) $status] ?? 'خطای ناشناخته ای رخ داده است.';
    }

    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(int|string|null $status): never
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
     * The message of the result code of a verification or a reversal.
     */
    private function translateResult(int|string|null $status): string
    {
        $translations = [
            -2 => ' تراکنش یافت نشد.',
            -6 => 'بیش از 30 دقیقه از زمان اجرای تراکنش گذشته است.',
            2 => 'درخواست تکراری می باشد.',
            5 => 'تراکنش برگشت خورده می باشد.',
            -104 => 'ترمینال ارسالی غیرفعال می باشد.',
            -105 => 'ترمینال ارسالی در سیستم موجود نمی باشد.',
            -106 => 'آدرس آی پی درخواستی غیر مجاز می باشد.',
            -107 => 'مبلغ برگشتی با مبلغ فاکتور همخوانی ندارد.',
            -108 => 'اطلاعات پرداخت با فاکتور همخوانی ندارد.',
        ];

        return $translations[(string) $status] ?? 'خطای ناشناخته ای رخ داده است.';
    }
}
