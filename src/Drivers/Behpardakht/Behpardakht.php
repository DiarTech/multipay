<?php

namespace Shetabit\Multipay\Drivers\Behpardakht;

use Carbon\Carbon;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Contracts\Settleable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PaymentRefusedException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\SettlementFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\SortsAnswers;
use Shetabit\Multipay\Traits\HasIranCurrency;
use SoapFault;

/**
 * Behpardakht Mellat, with the services of its guide, version 1.29 (Tir 1402), read on 2026-12-26 from a copy: the
 * company has no public address for it.
 *
 * @see https://fullkade.com/behpardakht/
 */
class Behpardakht extends Driver implements Inquirable, Settleable, Reversible, Refundable
{
    use SortsAnswers;
    use HasIranCurrency;

    private const string SUCCESS = '0';

    private const string ALREADY_VERIFIED = '43';

    private const string ALREADY_SETTLED = '45';

    private const string REVERSED = '48';

    /**
     * The codes of a payment that was not made: section 2.5 of the guide.
     */
    private const array NOT_PAID_CODES = [
        '11', '12', '13', '14', '15', '16', '17', '18', '19', '42', '54', '55', '98', '111', '114', '415', '995',
    ];

    /**
     * The codes of a payment that is not there to be settled any more: not found, or reversed.
     */
    private const array GONE_CODES = ['42', self::REVERSED, '54', '55'];

    /**
     * The codes of a gateway or a bank that is out of order, and an answer without a code.
     */
    private const array UNCLEAR_CODES = ['', '31', '34', '112', '113', '416'];

    /**
     * The codes of an order id that was used before.
     */
    private const array DUPLICATE_CODES = ['41', '51'];

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        '21', '23', '24', '25', '32', '33', '35', '41', '51', '61', '62', '412', '413', '414', '417', '418', '419',
        '421', ...self::NOT_PAID_CODES,
    ];

    /**
     * The codes of a reversal that was not accepted. One that was made before has its own code.
     */
    private const array REVERSAL_REFUSALS = [
        '21', '23', '24', '25', '32', '33', '35', '42', '44', '45', '46', '47', '54', '55', '421',
    ];

    /**
     * The codes that an earlier request for the same refund may be the reason of: the credit of the merchant, the sum of
     * the refunds, a settled payment and a failed settlement.
     */
    private const array REFUND_UNCLEAR = ['11', '19', '45', '61'];

    public const string PURCHASE_URL = '/pgwchannel/services/pgw?wsdl';
    public const string PAYMENT_URL = '/pgwchannel/startpay.mellat';
    public const string VERIFICATION_URL = '/pgwchannel/services/pgw?wsdl';

    /**
     * Behpardakht constructor.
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
        $purchaseData = $this->preparePurchaseData();

        // verify(), and every feature, need the order id of the purchase
        $this->invoice->detail('SaleOrderId', $purchaseData['orderId']);

        $method = $this->settings->cumulativeDynamicPayStatus ? 'bpCumulativeDynamicPayRequest' : 'bpPayRequest';
        [$code, $refId] = $this->call(self::PURCHASE_URL, $method, $purchaseData);

        // purchase was not successful
        if ($code !== self::SUCCESS || $refId === '') {
            throw $this->failure(
                PurchaseFailedException::class,
                $code === '21' ? 'پذیرنده معتبر نیست.' : $this->translateStatus($code),
                $code,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($refId);

        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL);

        $data = [
            'RefId' => $this->invoice->getTransactionId()
        ];

        if (!empty($this->invoice->getDetails()['mobile'])) {
            $data['MobileNo'] = $this->invoice->getDetails()['mobile'];
        }

        return $this->redirectWithForm($payUrl, $data, 'POST');
    }

    /**
     * Verify payment, which the gateway accepts within 20 minutes of it; after that it gives the money back by itself.
     *
     * It settles the payment too, unless the `autoSettle` setting is off: call settle() for it then, or reverse() to
     * give the money back. The invoice needs the `SaleOrderId` detail of the receipt for both.
     *
     * The gateway answers without an amount or an order id, so the callback has to be about the order of this invoice:
     * give the invoice its `SaleOrderId` detail of the purchase, or the uuid it was purchased with and the
     * `checkOrderId` setting. Without them `orderChecked` is false in the details of the receipt: compare its
     * `SaleOrderId` with the one of the order yourself then, or a payer can use the payment of a cheap order for an
     * expensive one.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function verify(): ReceiptInterface
    {
        $request = $this->getRequest();
        $resCode = $request->input('ResCode');

        // the payer brings the callback, so its refusal is not the word of the gateway
        if ($resCode != '0') {
            throw new InvalidPaymentException($this->translateStatus($resCode), (int) $resCode)
                ->withGatewayCode(is_scalar($resCode) ? (string) $resCode : null);
        }

        $isOrderChecked = $this->requireOwnCallback();
        $this->requireCallbackField('SaleReferenceId');

        $data = $this->prepareVerificationData();

        $receipt = $this->createReceipt($data['saleReferenceId']);
        $receipt->detail([
            'RefId' => $request->input('RefId'),
            'SaleOrderId' => $request->input('SaleOrderId'),
            'CardHolderPan' => $request->input('CardHolderPan'),
            'CardHolderInfo' => $request->input('CardHolderInfo'),
            'SaleReferenceId' => $request->input('SaleReferenceId'),
            'orderChecked' => $isOrderChecked,
        ]);
        $receipt->withFacts(PaymentFacts::read(
            referenceNumber: $data['saleReferenceId'],
            cardNumber: $request->input('CardHolderPan'),
            cardHash: $request->input('CardHolderInfo'),
            cardFromCallback: true,
        ));

        // step1: verify request
        [$code] = $this->call(self::VERIFICATION_URL, 'bpVerifyRequest', $data);
        $isRepeated = in_array($code, [self::ALREADY_VERIFIED, self::ALREADY_SETTLED], true);

        if ($code !== self::SUCCESS && !$isRepeated) {
            $this->notVerified($code, $data);
        }

        // step2: settle request, of a payment that was verified before too: its settlement may have been lost
        if ($code !== self::ALREADY_SETTLED && ($this->settings->autoSettle ?? true)) {
            // the order of a payment that was accepted before may be delivered, so it is never given back here
            $this->settleVerified($receipt, $data, !$isRepeated);
        }

        if ($isRepeated) {
            $exception = new PreviouslyVerifiedException($this->translateStatus($code), (int) $code)
                ->withGatewayCode($code);

            // it may be the payment of another order
            throw $isOrderChecked ? $exception->withReceipt($receipt) : $exception;
        }

        return $receipt;
    }

    /**
     * Settle the verified payment, which the merchant is not paid without. A payment that is settled already is fine.
     *
     * The invoice needs the reference id of the receipt, and its `SaleOrderId` as a detail.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function settle(): ReceiptInterface
    {
        $data = $this->saleData(InvalidPaymentException::class);
        [$code] = $this->call(self::VERIFICATION_URL, 'bpSettleRequest', $data);

        if ($code !== self::SUCCESS && $code !== self::ALREADY_SETTLED) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($code),
                $code,
                self::GONE_CODES,
                self::UNCLEAR_CODES
            );
        }

        return $this->createReceipt($data['saleReferenceId'])->detail('SaleOrderId', $data['saleOrderId']);
    }

    /**
     * Ask the gateway for the state of the payment.
     *
     * The gateway answers with one of its codes. The success code does not tell whether the payment is verified, so it
     * is a paid one: verify() is safe to call for it. The invoice needs the reference id of the payment, which is the
     * `SaleReferenceId` of the callback, and its `SaleOrderId` as a detail.
     *
     * @throws InvalidPaymentException
     * @throws \SoapFault
     */
    public function inquiry(): Inquiry
    {
        $data = $this->saleData(InvalidPaymentException::class);
        [$code] = $this->call(self::VERIFICATION_URL, 'bpInquiryRequest', $data);

        $status = match (true) {
            // no request of verification is found
            in_array($code, [self::SUCCESS, '44'], true) => PaymentStatus::PAID,
            // it is verified, is not settled, no settlement is found
            in_array($code, [self::ALREADY_VERIFIED, '46', '47'], true) => PaymentStatus::VERIFIED,
            $code === self::ALREADY_SETTLED => PaymentStatus::SETTLED,
            $code === self::REVERSED => PaymentStatus::REFUNDED,
            in_array($code, self::NOT_PAID_CODES, true) => PaymentStatus::FAILED,
            default => throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($code),
                $code,
                [],
                self::UNCLEAR_CODES
            ),
        };

        return new Inquiry('behpardakht', $status)
            ->detail(['code' => $code, 'message' => $this->translateStatus($code)])
            ->withFacts(PaymentFacts::read(referenceNumber: $data['saleReferenceId']));
    }

    /**
     * Take the whole payment back, before its settlement.
     *
     * The guide tells two limits: 3 hours after the verification, and the end of the day of the payment.
     *
     * The invoice needs the reference id of the receipt, and its `SaleOrderId` as a detail.
     *
     * @throws InvalidRefundException
     * @throws \SoapFault
     */
    public function reverse(): ReceiptInterface
    {
        $data = $this->saleData(InvalidRefundException::class);
        [$code] = $this->call(self::VERIFICATION_URL, 'bpReversalRequest', $data);

        if (!$this->isReversed($code)) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateStatus($code),
                $code,
                self::REVERSAL_REFUSALS,
                [...self::UNCLEAR_CODES, '61']
            );
        }

        return $this->createReceipt($data['saleReferenceId'])->detail('SaleOrderId', $data['saleOrderId']);
    }

    /**
     * The gateway takes a payment back within 3 hours, but not on another day.
     */
    public static function reversalMinutes(): int|null
    {
        return 180;
    }

    /**
     * Give the settled payment or a part of it back, from the credit of the merchant at the gateway.
     *
     * The invoice needs the reference id of the receipt, its `SaleOrderId` as a detail, and a `refundKey` detail of
     * your own for every refund. The gateway takes the key only once, so asking again after an unclear answer with the
     * same key never gives the money back twice.
     *
     * No code of the gateway is a refusal here: the guide (section 2.3.6) asks to look the refund up after every one but
     * the success.
     *
     * @throws InvalidRefundException
     * @throws \SoapFault
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $data = $this->saleData(InvalidRefundException::class);
        $key = $this->invoice->getDetail('refundKey');

        if (!is_scalar($key) || (string) $key === '') {
            throw new InvalidRefundException('The "refundKey" of the refund is missing.');
        }

        $rials = (int) round((float) $this->convertAmountToRial($amount ?? $this->invoice->getAmount()));

        if ($rials <= 0) {
            throw new InvalidRefundException('The amount of the refund is missing.');
        }

        // the order id of a refund may not be the one of a purchase
        $data['orderId'] = $this->numericUuid('refund-' . $key);
        $data['refundAmount'] = $rials;

        [$code, $refundId] = $this->call(self::VERIFICATION_URL, 'bpRefundRequest', $data);

        if ($code !== self::SUCCESS) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateStatus($code),
                $code,
                [],
                [...self::UNCLEAR_CODES, ...self::DUPLICATE_CODES, ...self::REFUND_UNCLEAR]
            );
        }

        return $this->createReceipt($refundId !== '' ? $refundId : $data['orderId'])->detail([
            'orderId' => $data['orderId'],
            'SaleOrderId' => $data['saleOrderId'],
            'SaleReferenceId' => $data['saleReferenceId'],
            'refundAmount' => $rials,
        ]);
    }

    /**
     * The gateway gives a part of a payment back too.
     */
    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Refuse a callback about another purchase than the one of the invoice, as section 2.4 of the guide asks.
     *
     * @return bool whether the order id of the invoice is known, so that the callback is about it
     *
     * @throws InvalidPaymentException
     */
    private function requireOwnCallback(): bool
    {
        $transactionId = (string) $this->invoice->getTransactionId();
        $orderId = $this->invoice->getDetail('SaleOrderId');

        if ($orderId === null && ($this->settings->checkOrderId ?? false)) {
            $orderId = $this->numericUuid();
        }

        foreach (['RefId' => $transactionId, 'SaleOrderId' => (string) $orderId] as $field => $expected) {
            $value = $this->getRequest()->input($field);

            if ($expected !== '' && (!is_scalar($value) || (string) $value !== $expected)) {
                throw new InvalidPaymentException('اطلاعات بازگشتی از درگاه با اطلاعات پرداخت مطابقت ندارد.');
            }
        }

        return (string) $orderId !== '';
    }

    /**
     * Fail the verification, and give the money back when the gateway clearly did not accept it, unless the
     * `reverseUnverified` setting is off.
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(string $code, array $data): never
    {
        $isGone = $code === self::REVERSED || (
            !in_array($code, self::UNCLEAR_CODES, true)
            && ($this->settings->reverseUnverified ?? true)
            && $this->tryToReverse($data)
        );

        throw $this->failure(
            InvalidPaymentException::class,
            $this->translateStatus($code),
            $code,
            $isGone ? [$code] : [...self::NOT_PAID_CODES, ...self::GONE_CODES],
            self::UNCLEAR_CODES
        );
    }

    /**
     * Settle the payment that was just verified.
     *
     * When the gateway clearly does not settle it, the money goes back, unless the `reverseUnsettled` setting is off.
     *
     * @param bool $isReversible whether the money may go back at all
     *
     * @throws InvalidPaymentException
     */
    private function settleVerified(Receipt $receipt, array $data, bool $isReversible): void
    {
        try {
            [$code] = $this->call(self::VERIFICATION_URL, 'bpSettleRequest', $data);
        } catch (SoapFault $fault) {
            throw new SettlementFailedException($receipt, 'پاسخی برای درخواست واریز دریافت نشد.', 0, $fault);
        }

        if ($code === self::SUCCESS || $code === self::ALREADY_SETTLED) {
            return;
        }

        $message = $this->translateStatus($code);
        $isGone = $code === self::REVERSED || (
            $isReversible
            && !in_array($code, self::UNCLEAR_CODES, true)
            && ($this->settings->reverseUnsettled ?? true)
            && $this->tryToReverse($data)
        );

        throw ($isGone
            ? new PaymentRefusedException($message, (int) $code)
            : new SettlementFailedException($receipt, $message, (int) $code))->withGatewayCode($code);
    }

    /**
     * Ask the gateway to give the money back, and tell whether it did.
     */
    private function tryToReverse(array $data): bool
    {
        try {
            return $this->isReversed($this->call(self::VERIFICATION_URL, 'bpReversalRequest', $data)[0]);
        } catch (SoapFault) {
            return false;
        }
    }

    private function isReversed(string $code): bool
    {
        return $code === self::SUCCESS || $code === self::REVERSED;
    }

    /**
     * The fields that name the payment in the services of the gateway, from the invoice.
     *
     * @param class-string<InvalidPaymentException> $exception
     *
     * @throws InvalidPaymentException
     */
    private function saleData(string $exception): array
    {
        $referenceId = $this->requireReferenceId($exception);
        $orderId = $this->invoice->getDetail('SaleOrderId');

        if (!is_scalar($orderId) || (string) $orderId === '') {
            throw new $exception('The "SaleOrderId" of the receipt is missing.');
        }

        return [
            'terminalId' => $this->settings->terminalId,
            'userName' => $this->settings->username,
            'userPassword' => $this->settings->password,
            'orderId' => $orderId,
            'saleOrderId' => $orderId,
            'saleReferenceId' => $referenceId,
        ];
    }

    /**
     * Call a method of the gateway, which answers with a code and, for some methods, an id after a comma.
     *
     * @return array{string, string} an empty code is an answer that tells nothing
     *
     * @throws \SoapFault
     */
    private function call(string $url, string $method, array $data): array
    {
        $answer = $this->newSoapClient($this->buildUrl($url))->$method($data);
        $value = is_object($answer) ? $answer->return ?? '' : '';
        $parts = explode(',', is_scalar($value) ? (string) $value : '', 2);

        return [trim($parts[0]), trim($parts[1] ?? '')];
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
        return new Receipt('behpardakht', $referenceId);
    }

    /**
     * Prepare data for payment verification
     */
    protected function prepareVerificationData(): array
    {
        $orderId = $this->getRequest()->input('SaleOrderId');
        $verifySaleOrderId = $this->getRequest()->input('SaleOrderId');
        $verifySaleReferenceId = $this->getRequest()->input('SaleReferenceId');

        return [
            'terminalId' => $this->settings->terminalId,
            'userName' => $this->settings->username,
            'userPassword' => $this->settings->password,
            'orderId' => $orderId,
            'saleOrderId' => $verifySaleOrderId,
            'saleReferenceId' => $verifySaleReferenceId
        ];
    }

    /**
     * Prepare data for purchasing invoice
     */
    protected function preparePurchaseData(): array
    {
        if (!empty($this->invoice->getDetails()['description'])) {
            $description = $this->invoice->getDetails()['description'];
        } else {
            $description = $this->settings->description;
        }

        $payerId = $this->invoice->getDetails()['payerId'] ?? 0;

        return [
            'terminalId' => $this->settings->terminalId,
            'userName' => $this->settings->username,
            'userPassword' => $this->settings->password,
            'callBackUrl' => $this->settings->callbackUrl,
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'localDate' => Carbon::now()->format('Ymd'),
            'localTime' => Carbon::now()->format('Gis'),
            'orderId' => $this->numericUuid(),
            'additionalData' => $description,
            'payerId' => $payerId
        ];
    }

    /**
     * Convert status to a readable message.
     *
     * @param $status
     */
    private function translateStatus(mixed $status): string
    {
        $translations = [
            '0' => 'تراکنش با موفقیت انجام شد',
            '11' => 'شماره کارت نامعتبر است',
            '12' => 'موجودی کافی نیست',
            '13' => 'رمز نادرست است',
            '14' => 'تعداد دفعات وارد کردن رمز بیش از حد مجاز است',
            '15' => 'کارت نامعتبر است',
            '16' => 'دفعات برداشت وجه بیش از حد مجاز است',
            '17' => 'کاربر از انجام تراکنش منصرف شده است',
            '18' => 'تاریخ انقضای کارت گذشته است',
            '19' => 'مبلغ برداشت وجه بیش از حد مجاز است',
            '111' => 'صادر کننده کارت نامعتبر است',
            '112' => 'خطای سوییچ صادر کننده کارت',
            '113' => 'پاسخی از صادر کننده کارت دریافت نشد',
            '114' => 'دارنده کارت مجاز به انجام این تراکنش نیست',
            '21' => 'پذیرنده نامعتبر است',
            '23' => 'خطای امنیتی رخ داده است',
            '24' => 'اطلاعات کاربری پذیرنده نامعتبر است',
            '25' => 'مبلغ نامعتبر است',
            '31' => 'پاسخ نامعتبر است',
            '32' => 'فرمت اطلاعات وارد شده صحیح نمی‌باشد',
            '33' => 'حساب نامعتبر است',
            '34' => 'خطای سیستمی',
            '35' => 'تاریخ نامعتبر است',
            '41' => 'شماره درخواست تکراری است',
            '42' => 'تراکنش Sale یافت نشد',
            '43' => 'قبلا درخواست Verify داده شده است',
            '44' => 'درخواست Verify یافت نشد',
            '45' => 'تراکنش Settle شده است',
            '46' => 'تراکنش Settle نشده است',
            '47' => 'تراکنش Settle یافت نشد',
            '48' => 'تراکنش Reverse شده است',
            '412' => 'شناسه قبض نادرست است',
            '413' => 'شناسه پرداخت نادرست است',
            '414' => 'سازمان صادر کننده قبض نامعتبر است',
            '415' => 'زمان جلسه کاری به پایان رسیده است',
            '416' => 'خطا در ثبت اطلاعات',
            '417' => 'شناسه پرداخت کننده نامعتبر است',
            '418' => 'اشکال در تعریف اطلاعات مشتری',
            '419' => 'تعداد دفعات ورود اطلاعات از حد مجاز گذشته است',
            '421' => 'IP نامعتبر است',
            '51' => 'تراکنش تکراری است',
            '54' => 'تراکنش مرجع موجود نیست',
            '55' => 'تراکنش نامعتبر است',
            '61' => 'خطا در واریز',
            '62' => 'مسیر بازگشت به سایت در دامنه ثبت شده برای پذیرنده قرار ندارد',
            '98' => 'سقف استفاده از رمز ایستا به پایان رسیده است',
            '995' => 'تعلق کارت به مشتری احراز نشد',
        ];

        $unknownError = 'خطای ناشناخته رخ داده است.';

        return is_int($status) || is_string($status) ? $translations[$status] ?? $unknownError : $unknownError;
    }
}
