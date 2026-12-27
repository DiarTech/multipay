<?php

namespace Shetabit\Multipay\Drivers\Payping;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\TimeoutException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * PayPing, with the services of its OpenAPI document (v3, last changed on 2026-12-13), read on 2026-12-26.
 *
 * @see https://docs.payping.ir/
 */
class Payping extends Driver implements Inquirable, Reversible
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [
        101, 102, 103, 104, 105, 107, 111, 112, 113, 116, 117, 118, 137, 138, 158, 159, 160, 161, 162, 163, 164, 165,
        166, 167, 168, 169,
    ];

    /**
     * The codes of a payment that is not paid, does not exist, or was given back because it was verified too late.
     */
    private const array PAYMENT_REFUSALS = [121, 122, 127, 170];

    /**
     * The codes of a payment that can not be reversed. Not that it is not refundable (134) or that it is too late (135): it
     * may have been reversed before.
     */
    private const array REVERSAL_REFUSALS = [121, 122, 127, 170];

    /**
     * The codes of a gateway or a bank that is out of order, or still busy with the request.
     */
    private const array UNCLEAR_CODES = [106, 108, 109, 114, 130, 155, 156];

    /**
     * The codes of a payment that was verified before.
     */
    private const array VERIFIED_CODES = [110, 123];

    public const string PURCHASE_URL = '/v3/pay/';
    public const string PAYMENT_URL = '/v3/pay/start/';
    public const string VERIFICATION_URL = '/v3/pay/verify/';
    public const string REVERSE_URL = '/v3/pay/reverse';
    public const string INQUIRY_URL = '/v3/report/';

    /**
     * Payping Client.
     */
    protected Client $client;

    /**
     * Payping constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     * @throws InvalidPaymentException
     */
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
     * Retrieve a value from the gateway's response, no matter how it is cased.
     */
    private function extractResponseValue(mixed $body, string $name) : mixed
    {
        if (!is_array($body)) {
            return null;
        }

        $key = array_find(
            array_keys($body),
            static fn ($key): bool => strcasecmp((string) $key, $name) === 0
        );

        return $key === null ? null : $body[$key];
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
        $name = $this->extractDetails('name');
        $mobile = $this->extractDetails('mobile');
        $email = $this->extractDetails('email');
        $description = $this->extractDetails('description');

        $data = [
            'amount' => $this->convertAmountToWholeTomans($this->invoice->getAmount()),
            'returnUrl' => $this->settings->callbackUrl,
            'payerIdentity' => $mobile ?: $email,
            'payerName' => $name,
            'description' => $description,
            'clientRefId' => $this->invoice->getUuid(),
        ];

        // only a payment that was purchased as reversible can be reversed
        if ($this->invoice->getDetail('isReversible') ?? $this->settings->isReversible ?? false) {
            $data['isReversible'] = true;
        }

        $response = $this->send('POST', self::PURCHASE_URL, PurchaseFailedException::class, $data);
        $body = $this->fields($response);
        $statusCode = $response->getStatusCode();

        if ($statusCode !== 200) {
            throw $this->failureOf(
                PurchaseFailedException::class,
                $body,
                $statusCode,
                self::PURCHASE_REFUSALS
            );
        }

        $paymentCode = $this->extractResponseValue($body, 'paymentCode');

        if (empty($paymentCode)) {
            throw new PurchaseFailedException($this->convertStatusCodeToMessage($statusCode));
        }

        $this->invoice->transactionId($paymentCode);


        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * @throws InvalidPaymentException
     * @throws PreviouslyVerifiedException
     * @throws TimeoutException when the gateway is still verifying the payment
     */
    public function verify() : ReceiptInterface
    {
        $refId = $this->callbackReferenceId();

        if (empty($refId)) {
            $this->notVerified('پارامترهای بازگشتی از درگاه معتبر نیست', 400);
        }

        $paymentCode = $this->invoice->getTransactionId();

        if ($paymentCode === null || $paymentCode === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        $callback = $this->callbackData();
        $callbackCode = $this->extractResponseValue($callback, 'paymentCode');

        // the callback has to be about the payment of the invoice
        if ($callbackCode !== null && (!is_scalar($callbackCode) || (string) $callbackCode !== (string) $paymentCode)) {
            $this->notVerified('اطلاعات بازگشتی از درگاه با اطلاعات پرداخت مطابقت ندارد.', 400);
        }

        $data = [
            'paymentRefId' => $refId,
            'paymentCode' => $paymentCode,
            'amount' => $this->convertAmountToWholeTomans($this->invoice->getAmount()),
        ];

        $response = $this->send('POST', self::VERIFICATION_URL, InvalidPaymentException::class, $data);
        $body = $this->fields($response);
        $statusCode = $response->getStatusCode();

        // the gateway is still verifying the payment, and asks to verify it again
        if ($statusCode === 202 || $statusCode === 502) {
            throw new TimeoutException('عملیات تایید تراکنش در حال پردازش است. لطفا مجددا تلاش نمایید.', $statusCode);
        }

        if ($statusCode !== 200) {
            $code = $this->errorCode($body);

            if (in_array($code, self::VERIFIED_CODES, true)) {
                throw $this->verifiedPreviously($code, $body, $refId, $paymentCode);
            }

            throw $this->failureOf(
                InvalidPaymentException::class,
                $body,
                $statusCode,
                self::PAYMENT_REFUSALS
            );
        }

        $this->requireAnswerAbout(
            $body,
            $refId,
            $paymentCode,
            InvalidPaymentException::class,
            'درگاه پاسخ روشنی به درخواست تایید تراکنش نداد.'
        );

        $receipt = $this->receiptOf($body, $refId);

        // the document asks the merchant to compare the amount of a verified payment
        if ($receipt->getFacts()->amount === null) {
            throw $this->unclear(InvalidPaymentException::class, 'درگاه مبلغ تراکنش را اعلام نکرد.');
        }

        $this->requireInvoiceAmount(
            $receipt,
            sent: $this->convertAmountToWholeTomans($this->invoice->getAmount()) * 10
        );

        return $receipt;
    }

    /**
     * The receipt of the payment the gateway tells about.
     */
    private function receiptOf(array $payment, string|int $refId) : Receipt
    {
        return $this->createReceipt($refId)->detail([
            'cardNumber' => $this->extractResponseValue($payment, 'cardNumber'),
            'code' => $this->extractResponseValue($payment, 'code'),
            'clientRefId' => $this->extractResponseValue($payment, 'clientRefId'),
        ])->withFacts(PaymentFacts::read(
            amount: $this->rials($this->extractResponseValue($payment, 'amount')),
            referenceNumber: $refId,
            cardNumber: $this->extractResponseValue($payment, 'cardNumber'),
            cardHash: $this->extractResponseValue($payment, 'cardHashPan'),
            fee: $this->rials($this->extractResponseValue($payment, 'businessWage')),
            paidAt: $this->utc($this->extractResponseValue($payment, 'payedDate')),
        ));
    }

    /**
     * The exception for a payment that was verified before, with its receipt when the answer names the payment and
     * tells its amount.
     *
     * @throws AmountMismatchException when the payment is of another amount than the invoice
     */
    private function verifiedPreviously(
        int $code,
        array $body,
        string|int $refId,
        string|int $paymentCode
    ) : PreviouslyVerifiedException {
        $exception = new PreviouslyVerifiedException('تراکنش قبلاً وریفای شده است', $code)->withGatewayCode($code);
        $payment = $this->extractResponseValue($this->extractResponseValue($body, 'metaData'), 'message');

        try {
            $this->requireAnswerAbout(
                is_array($payment) ? $payment : [],
                $refId,
                $paymentCode,
                InvalidPaymentException::class,
                ''
            );
        } catch (InvalidPaymentException) {
            return $exception;
        }

        $receipt = $this->receiptOf($payment, $refId);

        if ($receipt->getFacts()->amount === null) {
            return $exception;
        }

        $this->requireInvoiceAmount(
            $receipt,
            sent: $this->convertAmountToWholeTomans($this->invoice->getAmount()) * 10
        );

        return $exception->withReceipt($receipt);
    }

    /**
     * Ask the gateway for the state of the payment. The token needs the `pay:read` permission.
     *
     * The document tells the amount of a report in rials at one place and in toman at another, so it is no fact of the
     * inquiry; the details hold it.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry() : Inquiry
    {
        $path = self::INQUIRY_URL . rawurlencode($this->requireTransactionId());
        $response = $this->send('GET', $path, InvalidPaymentException::class);
        $body = $this->fields($response);
        $state = $this->extractResponseValue($body, 'paymentStatus');

        if ($response->getStatusCode() !== 200 || !is_numeric($state)) {
            throw $this->failureOf(InvalidPaymentException::class, $body, $response->getStatusCode(), []);
        }

        $status = match ((int) $state) {
            0 => PaymentStatus::PENDING,
            5 => PaymentStatus::PAID,
            10 => PaymentStatus::FAILED,
            15 => PaymentStatus::VERIFIED,
            20, 30 => PaymentStatus::REFUNDED,
            25 => PaymentStatus::SETTLED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('payping', $status)
            ->detail($body)
            ->withFacts(PaymentFacts::read(
                referenceNumber: $this->extractResponseValue($body, 'ipgRefId'),
                cardNumber: $this->extractResponseValue($body, 'cardNo'),
                paidAt: $this->utc($this->extractResponseValue($body, 'payDate')),
            ));
    }

    /**
     * Take the whole payment back within 30 minutes of it.
     *
     * The payment has to be purchased as reversible, with the `isReversible` setting or detail. The invoice needs the
     * reference id of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function reverse() : ReceiptInterface
    {
        $refId = $this->requireReferenceId(InvalidRefundException::class);
        $response = $this->send('POST', self::REVERSE_URL, InvalidRefundException::class, [
            'paymentRefId' => is_numeric($refId) ? (int) $refId : $refId,
            'paymentCode' => $this->requireTransactionId(InvalidRefundException::class),
        ]);
        $body = $this->fields($response);

        if ($response->getStatusCode() !== 200) {
            throw $this->failureOf(
                InvalidRefundException::class,
                $body,
                $response->getStatusCode(),
                self::REVERSAL_REFUSALS
            );
        }

        $this->requireAnswerAbout(
            $body,
            $refId,
            $this->invoice->getTransactionId(),
            InvalidRefundException::class,
            'درگاه پاسخ روشنی به درخواست بازگشت وجه نداد.'
        );

        return $this->createReceipt($refId)->detail($body);
    }

    /**
     * The gateway takes a payment back within 30 minutes of it.
     */
    public static function reversalMinutes() : int|null
    {
        return 30;
    }

    /**
     * Send the given data to the payment gateway.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $method, string $path, string $exception, array|null $data = null) : ResponseInterface
    {
        return $this->ask($method, $this->buildUrl($path), [
            ...($data === null ? [] : ['json' => $data]),
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'bearer '.$this->settings->merchantId,
            ],
        ], $exception);
    }

    /**
     * Refuse an answer that does not name the payment, or that names another one.
     *
     * The gateway confirms a verification and a reversal with the `paymentRefId` and the `code` of the payment.
     *
     * @param class-string<InvalidPaymentException> $exception what the step throws
     *
     * @throws InvalidPaymentException
     */
    private function requireAnswerAbout(
        array $body,
        string|int $refId,
        string|int|null $paymentCode,
        string $exception,
        string $message
    ) : void {
        // an answer without it is none of the gateway, whose errors have a code of their own
        $hasRefId = $this->isId($this->extractResponseValue($body, 'paymentRefId'));

        foreach (['paymentRefId' => $refId, 'code' => $paymentCode] as $field => $expected) {
            $value = $this->extractResponseValue($body, $field);

            if (!$this->isId($value)) {
                continue;
            }

            if ((string) $value !== (string) $expected) {
                throw $hasRefId
                    ? new $exception('پاسخ درگاه درباره‌ی این پرداخت نیست.')
                    : $this->unclear($exception, $message);
            }
        }

        // the reference id came with the browser of the payer: only the code is the one of the purchase
        if (!$this->isId($this->extractResponseValue($body, 'code'))) {
            throw $this->unclear($exception, $message);
        }
    }

    /**
     * The exception for an error answer of the gateway.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param list<int>                                                     $refusals
     */
    private function failureOf(
        string $exception,
        array $body,
        int $statusCode,
        array $refusals
    ) : PurchaseFailedException|InvalidPaymentException {
        $code = $this->errorCode($body);
        $message = $this->errorMessage($body, $statusCode);

        // 202 and 502 ask to send the request again
        if (in_array($statusCode, [202, 502], true) && !in_array($code, $refusals, true)) {
            return $this->unclear($exception, $message, $code ?? $statusCode)->withGatewayCode($code);
        }

        return $this->failure(
            $exception,
            $message,
            $code,
            $refusals,
            self::UNCLEAR_CODES,
            $code ?? $statusCode
        );
    }

    /**
     * An amount of the gateway, which is in toman, in rials.
     */
    private function rials(mixed $toman) : int|float|null
    {
        return is_numeric($toman) ? $toman * 10 : null;
    }

    /**
     * A time of the gateway, which is in UTC without telling it.
     */
    private function utc(mixed $time) : mixed
    {
        return is_string($time) && preg_match('/\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/', $time) === 1 ? $time . 'Z' : $time;
    }

    /**
     * The `data` of the callback.
     */
    private function callbackData() : array|null
    {
        $data = $this->getRequest()->input('data');
        $callback = is_string($data) ? json_decode($data, true) : null;

        return is_array($callback) ? $callback : null;
    }

    /**
     * The reference id of the payment: `paymentRefId` of the callback's `data`, or `refid` of older callbacks.
     */
    private function callbackReferenceId() : string|int|null
    {
        $callback = $this->callbackData();
        $refId = $callback !== null
            ? $this->extractResponseValue($callback, 'paymentRefId')
            : $this->getRequest()->input('refid');

        return is_string($refId) || is_int($refId) ? $refId : null;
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
        return new Receipt('payping', $referenceId);
    }

    /**
     * Trigger an exception
     *
     * @param $message
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(string|null $message, int $status): never
    {
        throw new InvalidPaymentException($message, $status);
    }

    /**
     * Retrieve related message to given status code
     *
     * @param $statusCode
     */
    private function convertStatusCodeToMessage(int $statusCode) : string
    {
        $messages = [
            400 => 'مشکلی در ارسال درخواست وجود دارد',
            401 => 'عدم دسترسی',
            403 => 'دسترسی غیر مجاز',
            404 => 'آیتم درخواستی مورد نظر موجود نمی باشد',
            500 => 'مشکلی در سرور درگاه پرداخت رخ داده است',
            503 => 'سرور درگاه پرداخت در حال حاضر قادر به پاسخگویی نمی باشد',
        ];

        $unknown = 'خطای ناشناخته ای در درگاه پرداخت رخ داده است';

        return $messages[$statusCode] ?? $unknown;
    }

    /**
     * The error code of the gateway (`metaData.code`) in an error answer.
     */
    private function errorCode(mixed $body) : int|null
    {
        $code = $this->extractResponseValue($this->extractResponseValue($body, 'metaData'), 'code');

        return is_numeric($code) ? (int) $code : null;
    }

    /**
     * The messages of an error answer of the gateway, or the message of its status code.
     */
    private function errorMessage(mixed $body, int $statusCode) : string
    {
        $errors = $this->extractResponseValue($this->extractResponseValue($body, 'metaData'), 'errors');
        $messages = [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            $message = $this->extractResponseValue($error, 'message');

            if (is_string($message) && trim($message) !== '') {
                $messages[] = trim($message);
            }
        }

        $detail = $this->extractResponseValue($body, 'detail');

        if ($messages === [] && is_string($detail) && trim($detail) !== '') {
            $messages[] = trim($detail);
        }

        return $messages === [] ? $this->convertStatusCodeToMessage($statusCode) : implode(' | ', $messages);
    }
}
